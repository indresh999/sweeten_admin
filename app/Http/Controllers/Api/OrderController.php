<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\CartItem;
use App\Models\UserAddress;
use App\Models\AppOwnerUser;
use App\Models\CancelReason;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\AppUser;
use App\Models\AppSetting;
use App\Models\DeliveryTimeline;
use App\Models\ShopReview;
use App\Services\NotificationService;
use App\Services\CustomerIdentity;
use App\Services\CartPricingService;
use App\Services\CheckoutCharges;
use App\Services\CheckoutQuoteToken;
use App\Services\FulfillmentService;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use App\Models\Item;
use App\Models\ItemComboComponent;
use App\Models\Wallet;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    // ── Helpers ────────────────────────────────────────────
    private function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r    = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a    = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        $a = min(1.0, max(0.0, $a));
        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    private function getDeliveryCharge(float $distance, float $orderAmount): float
    {
        return (new CheckoutCharges)->delivery($distance, $orderAmount);
    }

    private function getPlatformFees(float $orderAmount): object
    {
        return (new CheckoutCharges)->platform($orderAmount);
    }

    private function addTimeline(int $orderId, string $status, ?string $message = null): void
    {
        DeliveryTimeline::create([
            'order_id'   => $orderId,
            'status'     => $status,
            'message'    => $message ?? ucfirst(str_replace('_', ' ', $status)),
            'created_at' => now(),
        ]);
    }

    public function quoteOrder(Request $request): JsonResponse
    {
        // One calculation/validation path; quote mode rolls back its read-lock transaction before any writes.
        return $this->checkout($request, true);
    }

    public function createOrder(Request $request): JsonResponse
    {
        return $this->checkout($request, false);
    }

    // ── Shared checkout engine ─────────────────────────────
    private function checkout(Request $request, bool $quoteOnly): JsonResponse
    {
        CustomerIdentity::enforce($request);
        if ($request->has('use_wallet')) {
            if ($request->has('wallet_use') && $request->boolean('wallet_use') !== $request->boolean('use_wallet')) {
                return response()->json(['status' => false, 'message' => 'Conflicting wallet options.'], 422);
            }
            $request->merge(['wallet_use' => $request->input('use_wallet')]);
        }
        if ($request->hasHeader('Idempotency-Key')) {
            $request->merge(['idempotency_key' => $request->header('Idempotency-Key')]);
        }
        $validator = Validator::make($request->all(), [
            'user_id'              => 'required|exists:app_users,id',
            'shop_id'              => 'nullable|integer|exists:app_owner_shops,shop_id',
            'address_id'           => 'required|exists:user_addresses,id',
            'payment_method'       => 'required|in:cod,online,wallet',
            'coupon_code'          => 'nullable|string|max:50',
            'wallet_use'           => 'nullable|boolean',
            'use_wallet'           => 'nullable|boolean',
            'expected_amount'      => 'nullable|numeric|min:0',
            'quote_token'          => 'nullable|string|max:100',
            'special_instructions' => 'nullable|string|max:500',
            'idempotency_key'      => 'nullable|string|min:16|max:100',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'errors' => $validator->errors()], 422);
        }
        if ($request->payment_method === 'online') {
            return response()->json([
                'status' => false, 'code' => 'UNSUPPORTED_PAYMENT_METHOD',
                'message' => 'Online payment is not supported. Please select cash on delivery.',
                'errors' => ['payment_method' => ['Online payment requires a verified gateway capture workflow, which is not available.']],
            ], 422);
        }

        DB::beginTransaction();
        try {
            $user = AppUser::whereKey($request->user_id)->lockForUpdate()->firstOrFail();
            $previous = !$quoteOnly && $request->filled('idempotency_key')
                ? Order::where('user_id', $user->id)->where('idempotency_key', $request->idempotency_key)->first()
                : null;
            if (!$request->filled('shop_id')) {
                $request->merge(['shop_id' => $previous?->shop_id ?? CartItem::where('user_id', $user->id)->value('owner_id')]);
            }
            $fingerprint = hash('sha256', json_encode([
                (int) $request->shop_id, (int) $request->address_id, $request->payment_method,
                strtoupper(trim($request->coupon_code ?? '')), $request->boolean('wallet_use'),
                $request->special_instructions,
            ]));
            if (!$quoteOnly && $request->filled('idempotency_key')) {
                if ($previous) {
                    DB::rollBack();
                    if (!hash_equals($previous->checkout_fingerprint, $fingerprint)) {
                        return response()->json(['status' => false, 'message' => 'Idempotency key was used for a different checkout.'], 409);
                    }
                    return response()->json(['status' => true, 'message' => 'Order already placed.', 'data' => $previous->load('items')]);
                }
            }
            // Validate address belongs to user
            $address = UserAddress::where('id', $request->address_id)
                ->where('user_id', $request->user_id)
                ->lockForUpdate()
                ->first();
            if (!$address) {
                throw ValidationException::withMessages(['address_id' => 'Address does not belong to this customer.']);
            }

            // Get cart items for this shop
            $cartItems = CartItem::with([
                'item',
                'item.variants' => fn($q) => $q->where('status', 'active'),
            ])
            ->where('user_id', $request->user_id)
            ->where('owner_id', $request->shop_id)
            ->orderBy('item_id')->orderBy('variant_id')->orderBy('id')
            ->lockForUpdate()
            ->get();

            if ($cartItems->isEmpty()) {
                DB::rollBack();
                return response()->json(['status' => false, 'message' => 'Your cart is empty.'], 422);
            }
            if (CartItem::where('user_id', $user->id)->where('owner_id', '!=', $request->shop_id)->exists()) {
                throw ValidationException::withMessages(['shop_id' => 'Your cart contains items from another shop.']);
            }
            // Lock the catalog rows, not just the cart, before reserving shared item stock.
            $components = ItemComboComponent::whereIn('combo_id', $cartItems->pluck('item_id'))
                ->orderBy('id')->lockForUpdate()->get()->groupBy('combo_id');
            $catalogIds = $cartItems->pluck('item_id')->merge($components->flatten(1)->pluck('item_id'))->unique();
            $catalog = Item::whereIn('id', $catalogIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $pricing = new CartPricingService;
            $stockRequired = [];

            $minOrder = (float) AppSetting::get('min_order_amount', 0);

            // Build order items & calculate subtotal
            $totalAmount    = 0.0;
            $totalGst       = 0.0;
            $orderItemsData = [];

            foreach ($cartItems as $cart) {
                $item = $catalog->get($cart->item_id);
                if (!$item || $item->status !== 'active' || (int) $item->shop_id !== (int) $request->shop_id) {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => "'{$item?->item_name}' is no longer available."], 422);
                }
                foreach ($components->get($item->id, collect()) as $component) {
                    $componentItem = $catalog->get($component->item_id);
                    if (!$componentItem || $componentItem->status !== 'active'
                        || (int) $componentItem->shop_id !== (int) $item->shop_id) {
                        throw ValidationException::withMessages(['item_id' => 'A combo component is no longer available.']);
                    }
                    // The finalized reservation/release interface only supports stock on the ordered item.
                    // Never sell a component-defined combo when that would bypass tracked component stock.
                    if ($item->track_inventory || $componentItem->track_inventory || $componentItem->isCombo()) {
                        throw ValidationException::withMessages(['item_id' => 'This combo requires unsupported component inventory reservations and cannot currently be ordered.']);
                    }
                }

                $variant = $pricing->variant($item, $cart->variant_id, true);
                $line = $pricing->line($item, $variant, $cart->quantity);
                $mrp = $line['mrp'];
                $unitPrice = $line['unit_price'];
                $gstPct = $line['gst_percent'];
                $lineTotal = $line['line_total'];
                $lineGst = $line['gst_amount'];
                $stockRequired[$item->id] = ($stockRequired[$item->id] ?? 0) + $cart->quantity;

                $totalAmount += $lineTotal;
                $totalGst    += $lineGst;

                $orderItemsData[] = [
                    'item_id'     => $item->id,
                    'variant_id'  => $variant?->id,
                    'quantity'    => $cart->quantity,
                    'price'       => $mrp,
                    'offer_price' => $unitPrice,
                    'item_total'  => $lineTotal,
                    'gst_amount'  => round($lineGst, 2),
                    'item_snapshot' => [
                        'name'        => $item->item_name,
                        'item_name'   => $item->item_name,
                        'image'       => is_array($item->images) ? ($item->images[0] ?? null) : null,
                        'category_id' => $item->category_id,
                        'gst_percent' => $gstPct,
                        'tax_percent' => $line['tax_percent'],
                        'is_tax_inclusive' => (bool) $item->is_tax_inclusive,
                        'inventory_reserved' => (bool) $item->track_inventory,
                        'is_veg'      => (bool) $item->is_veg,
                        'variant_label'=> $variant?->label,
                    ],
                ];
            }
            foreach ($stockRequired as $itemId => $quantity) {
                $item = $catalog[$itemId];
                if ($quantity > min(50, (int) ($item->max_quantity ?? 50))) {
                    throw ValidationException::withMessages(['quantity' => 'Combined item quantity exceeds the maximum.']);
                }
                if ($item->track_inventory) {
                    if ($item->stock_quantity < $quantity) {
                        throw ValidationException::withMessages(['quantity' => "Insufficient stock for {$item->item_name}."]);
                    }
                }
            }

            if ($totalAmount < $minOrder && $minOrder > 0) {
                DB::rollBack();
                return response()->json(['status' => false, 'message' => "Minimum order amount is ₹{$minOrder}."], 422);
            }

            // Distance & charges
            $shop           = AppOwnerUser::where('shop_id', $request->shop_id)->lockForUpdate()->firstOrFail();
            if ($shop->status !== 'active') {
                throw ValidationException::withMessages(['shop_id' => 'This shop is currently unavailable.']);
            }
            if (!$shop->isOpenNow()) {
                throw ValidationException::withMessages(['shop_id' => 'This shop is currently closed.']);
            }
            foreach ([$address->lat, $address->lng, $shop->latitude, $shop->longitude] as $coordinate) {
                if ($coordinate === null || !is_numeric($coordinate)) {
                    throw ValidationException::withMessages(['address_id' => 'Valid delivery and shop coordinates are required.']);
                }
            }
            if (abs((float) $address->lat) > 90 || abs((float) $shop->latitude) > 90
                || abs((float) $address->lng) > 180 || abs((float) $shop->longitude) > 180) {
                throw ValidationException::withMessages(['address_id' => 'Coordinates are outside their valid range.']);
            }
            $distance       = $this->haversine($address->lat ?? 0, $address->lng ?? 0, $shop->latitude ?? 0, $shop->longitude ?? 0);
            $maxRadius = (float) AppSetting::get('max_delivery_radius_km', 10);
            if ($maxRadius > 0 && $distance > $maxRadius) {
                throw ValidationException::withMessages(['address_id' => 'This address is outside the delivery area.']);
            }
            $deliveryCharge = $this->getDeliveryCharge($distance, $totalAmount);
            $fees           = $this->getPlatformFees($totalAmount);
            $handlingFee    = max(0, (float) ($fees->handling_fee ?? 0));
            $packingFee     = max(0, (float) ($fees->packing_fee  ?? 0));

            // Coupon
            $discountAmount = 0.0;
            $couponId       = null;
            $couponCode     = null;
            $coupon = null;

            if ($request->filled('coupon_code')) {
                $coupon = Coupon::where('code', strtoupper(trim($request->coupon_code)))->lockForUpdate()->first();
                if (!$coupon || !$coupon->isValid()) {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => 'Invalid or expired coupon.'], 422);
                }
                $usedCount = CouponUsage::where('coupon_id', $coupon->id)->where('user_id', $request->user_id)->count();
                if ($usedCount >= $coupon->usage_per_user) {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => 'Coupon usage limit reached.'], 422);
                }
                $eligibleAmount = collect($orderItemsData)->sum(fn ($line) => $coupon->appliesTo($catalog[$line['item_id']]) ? $line['item_total'] : 0);
                if ($eligibleAmount <= 0 || $eligibleAmount < (float) $coupon->min_order_amount) {
                    throw ValidationException::withMessages(['coupon_code' => 'Coupon does not apply to these items or its minimum has not been reached.']);
                }
                $discountAmount = $coupon->calculateDiscount($eligibleAmount);
                // Discounts reduce taxable value, with cent-exact allocation across eligible lines.
                $eligibleLines = array_filter($orderItemsData, fn ($line) => $coupon->appliesTo($catalog[$line['item_id']]));
                $shares = $pricing->discountShares(array_map(fn ($line) => $line['item_total'], $eligibleLines), $discountAmount);
                foreach ($shares as $index => $lineDiscount) {
                    $orderItemsData[$index]['item_snapshot']['discount_amount'] = $lineDiscount;
                    $orderItemsData[$index]['gst_amount'] = round(($orderItemsData[$index]['item_total'] - $lineDiscount) * $orderItemsData[$index]['item_snapshot']['tax_percent'] / 100, 2);
                }
                $totalGst = array_sum(array_column($orderItemsData, 'gst_amount'));
                $couponId       = $coupon->id;
                $couponCode     = $coupon->code;
            }

            // Wallet
            $walletUsed = 0.0;
            $wallet = null;
            if ($request->boolean('wallet_use') || $request->payment_method === 'wallet') {
                $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();
                $payable     = $totalAmount + $totalGst + $deliveryCharge + $handlingFee + $packingFee - $discountAmount;
                $walletUsed  = round(min(max(0, (float) ($wallet?->balance ?? 0)), max(0, $payable)), 2);
                if ($request->payment_method === 'wallet' && $walletUsed < round($payable, 2)) {
                    throw ValidationException::withMessages(['payment_method' => 'Insufficient wallet balance.']);
                }
            }

            $finalAmount = max(0.0, $totalAmount + $totalGst + $deliveryCharge + $handlingFee + $packingFee - $discountAmount - $walletUsed);
            $quote = [
                'subtotal' => round($totalAmount, 2), 'gst_amount' => round($totalGst, 2),
                'delivery_charge' => round($deliveryCharge, 2), 'handling_fee' => round($handlingFee, 2),
                'packing_fee' => round($packingFee, 2), 'discount_amount' => round($discountAmount, 2),
                'wallet_used' => round($walletUsed, 2), 'final_amount' => round($finalAmount, 2),
            ];
            // Canonicalize line/component order so identical carts do not depend on DB retrieval order.
            // Include snapshots as well as amounts: equal totals do not imply equal customer consent.
            $signedLines = $orderItemsData;
            usort($signedLines, fn ($a, $b) => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
            $signedComponents = $components->flatten(1)->map(fn ($component) => [
                'combo_id' => (int) $component->combo_id, 'item_id' => (int) $component->item_id,
                'variant_id' => $component->variant_id === null ? null : (int) $component->variant_id,
                'quantity' => (int) $component->quantity,
            ])->all();
            usort($signedComponents, fn ($a, $b) => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
            $quote['quote_token'] = CheckoutQuoteToken::sign([
                'version' => 1, 'user_id' => (int) $user->id, 'shop_id' => (int) $shop->shop_id,
                'shop_coordinates' => [(float) $shop->latitude, (float) $shop->longitude],
                'lines' => $signedLines, 'components' => $signedComponents,
                'address' => $address->only(['id', 'user_id', 'label', 'address_line', 'city', 'state', 'pincode', 'lat', 'lng']),
                'coupon' => $coupon?->only(['id', 'code', 'discount_type', 'discount_value', 'min_order_amount',
                    'max_discount_amount', 'applicable_to', 'applicable_ids', 'valid_from', 'valid_until']),
                'payment_method' => $request->payment_method, 'use_wallet' => $request->boolean('wallet_use'),
                'special_instructions' => $request->special_instructions,
                'quote' => $quote,
            ]);
            if ($quoteOnly) {
                DB::rollBack();
                return response()->json(['status' => true, 'data' => $quote]);
            }
            if ($request->filled('quote_token') && !hash_equals($quote['quote_token'], $request->quote_token)) {
                DB::rollBack();
                return response()->json([
                    'status' => false, 'code' => 'CHECKOUT_CHANGED',
                    'message' => 'Your checkout has changed. Please review and confirm a fresh quote.', 'data' => $quote,
                ], 409);
            }
            if ($request->filled('expected_amount')
                && (int) round((float) $request->expected_amount * 100) !== (int) round($finalAmount * 100)) {
                DB::rollBack();
                return response()->json([
                    'status' => false, 'code' => 'ORDER_TOTAL_CHANGED',
                    'message' => 'Your order total has changed. Please review the updated quote.', 'data' => $quote,
                ], 409);
            }

            // No mutations above this point: quotes and rejected stale totals never reserve inventory or spend money.
            foreach ($stockRequired as $itemId => $quantity) {
                if ($catalog[$itemId]->track_inventory) {
                    $catalog[$itemId]->decrement('stock_quantity', $quantity);
                }
            }

            // Create order
            $order = Order::create([
                'user_id'              => $request->user_id,
                'shop_id'              => $request->shop_id,
                'total_amount'         => round($totalAmount, 2),
                'gst_amount'           => round($totalGst, 2),
                'tax_amount'           => round($totalGst, 2),
                'delivery_charge'      => round($deliveryCharge, 2),
                'handling_fee'         => round($handlingFee, 2),
                'packing_fee'          => round($packingFee, 2),
                'discount_amount'      => round($discountAmount, 2),
                'wallet_used'          => round($walletUsed, 2),
                'final_amount'         => round($finalAmount, 2),
                'coupon_id'            => $couponId,
                'coupon_code'          => $couponCode,
                'payment_method'       => $request->payment_method,
                'payment_status'       => round($finalAmount, 2) <= 0 ? 'paid' : 'pending',
                'idempotency_key'      => $request->idempotency_key,
                'checkout_fingerprint' => $request->filled('idempotency_key') ? $fingerprint : null,
                'status'               => 'pending',
                'special_instructions' => $request->special_instructions,
                'address_label'        => $address->label,
                'address_line'         => $address->address_line,
                'city'                 => $address->city,
                'state'                => $address->state,
                'pincode'              => $address->pincode,
                'lat'                  => $address->lat,
                'lng'                  => $address->lng,
                'expected_delivery_at' => ($minutes = AppSetting::get('default_delivery_minutes'))
                    ? now()->addMinutes((int) $minutes)
                    : null,
            ]);

            // Create order items
            foreach ($orderItemsData as $d) {
                OrderItem::create([
                    'order_id'    => $order->id,
                    'item_id'     => $d['item_id'],
                    'variant_id'  => $d['variant_id'],
                    'quantity'    => $d['quantity'],
                    'price'       => $d['price'],
                    'offer_price' => $d['offer_price'],
                    'item_total'  => $d['item_total'],
                    'gst_amount'  => $d['gst_amount'],
                    'item'        => $d['item_snapshot'],
                ]);
            }

            // Record coupon usage
            if ($couponId) {
                CouponUsage::create([
                    'coupon_id'      => $couponId,
                    'user_id'        => $request->user_id,
                    'order_id'       => $order->id,
                    'discount_given' => $discountAmount,
                ]);
                Coupon::where('id', $couponId)->increment('used_count');
            }

            // Debit wallet
            if ($walletUsed > 0) {
                $wallet->debit($walletUsed, 'Payment for Order #' . $order->id, 'order', $order->id);
            }

            // Clear cart
            CartItem::where('user_id', $request->user_id)->where('owner_id', $request->shop_id)->delete();

            // Timeline
            $this->addTimeline($order->id, 'placed', 'Order placed successfully');

            DB::commit();

            // Notify user
            try {
                NotificationService::orderPlaced($request->user_id, $order->id);
            } catch (\Throwable $notificationError) {
                Log::warning('[Order] Notification failed for #' . $order->id . ': ' . $notificationError->getMessage());
            }

            Log::info('[Order] Created #' . $order->id . ' by user ' . $request->user_id . ' amount ₹' . $finalAmount);

            return response()->json([
                'status'  => true,
                'message' => 'Order placed successfully!',
                'data'    => $order->load(['items']),
            ], 201);

        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json(['status' => false, 'errors' => $e->errors()], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[Order] createOrder failed: ' . $e->getMessage());
            return response()->json(['status' => false, 'message' => 'Could not place order. Please try again.'], 500);
        }
    }

    // ── List User Orders ───────────────────────────────────
    public function listUserOrders(Request $request): JsonResponse
    {
        // Resolve user from auth token — no user_id param needed
        $user   = $request->user();
        $userId = $user?->id ?? $request->integer('user_id');

        if (!$userId) {
            return response()->json(['status' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $perPage = max(1, min((int) $request->get('per_page', 10), 50));
        $tab     = $request->get('tab', 'all'); // all | active | past

        $query = Order::with([
            'items:id,order_id,item_id,quantity,price,offer_price,item_total,item',
            'owner:shop_id,restaurant_name,city',
            'owner.images' => fn($q) => $q->whereNotNull('image_path')->where('image_path', '!=', '')->orderBy('sort_order')->limit(1),
        ])
        ->where('user_id', $userId)
        ->orderByDesc('created_at');

        match ($tab) {
            'active' => $query->whereIn('status', ['pending', 'accepted', 'preparing', 'ready', 'out_for_delivery']),
            'past'   => $query->whereIn('status', ['delivered', 'cancelled']),
            default  => null,
        };

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $paginated = $query->paginate($perPage);

        $paginated->getCollection()->transform(fn($o) => $this->formatOrderSummary($o));

        return response()->json(['status' => true, 'data' => $paginated]);
    }

    private function formatOrderSummary(Order $o): array
    {
        $items   = $o->items ?? collect();
        $shopImg = $o->owner?->images->first();
        $imgUrl  = $shopImg ? asset('storage/' . $shopImg->image_path) : null;

        // item name lives in the JSON snapshot column `item`
        $names     = $items->take(3)->map(fn($i) => ($i->item['item_name'] ?? $i->item['name'] ?? 'Item'))->join(', ');
        $extra     = max(0, $items->count() - 3);
        $itemsText = $extra > 0 ? "$names +$extra more" : $names;

        return [
            'id'           => $o->id,
            'status'       => $o->status,
            'payment_method' => $o->payment_method,
            'payment_status' => $o->payment_status,
            'shop_name'    => $o->owner?->restaurant_name ?? '—',
            'shop_city'    => $o->owner?->city,
            'shop_image'   => $imgUrl,
            'items_text'   => $itemsText,
            'items_count'  => $items->count(),
            'subtotal'      => (float) $o->total_amount,
            'gst_amount'    => (float) ($o->gst_amount     ?? 0),
            'delivery'      => (float) ($o->delivery_charge ?? 0),
            'handling_fee'  => (float) ($o->handling_fee   ?? 0),
            'packing_fee'   => (float) ($o->packing_fee    ?? 0),
            'discount'      => (float) ($o->discount_amount ?? 0),
            'wallet_used'   => (float) ($o->wallet_used ?? 0),
            'final_amount'  => (float) $o->final_amount,
            'address'      => trim(implode(', ', array_filter([$o->address_line, $o->city]))),
            'placed_at'    => $o->created_at?->toISOString(),
            'expected_at'  => $o->expected_delivery_at?->toISOString(),
            'can_cancel'   => !in_array($o->status, ['cancelled', 'delivered', 'out_for_delivery']),
            'can_rate'     => $o->status === 'delivered' && is_null($o->rated_at),
        ];
    }

    // ── Get Single Order ───────────────────────────────────
    public function getOrderById(int $id): JsonResponse
    {
        $user = request()->user();

        $order = Order::with([
            'items:id,order_id,item_id,variant_id,quantity,price,offer_price,item_total,item',
            'owner:shop_id,restaurant_name,restaurant_address,city,latitude,longitude',
            'owner.images' => fn($q) => $q->whereNotNull('image_path')->where('image_path', '!=', '')->orderBy('sort_order')->limit(1),
            'timeline:id,order_id,status,message,created_at',
            'assignment.boy:id,full_name,phone_number,vehicle_type',
            'cancelReason:id,reason',
            'coupon:id,code,title,discount_type,discount_value',
        ])->find($id);

        if (!$order) {
            return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
        }

        // Ownership guard — only the order's user can fetch it
        if (!$user || (int) $order->user_id !== (int) $user->id) {
            return response()->json(['status' => false, 'message' => 'Forbidden.'], 403);
        }

        $shopImg = $order->owner?->images->first();

        return response()->json([
            'status' => true,
            'data'   => array_merge($this->formatOrderSummary($order), [
                'items'         => $order->items->map(fn($i) => [
                    'name'       => $i->item['item_name'] ?? $i->item['name'] ?? 'Item',
                    'variant'    => $i->item['variant_label'] ?? null,
                    'qty'        => (int) $i->quantity,
                    'unit_price' => (float) ($i->offer_price ?? $i->price),
                    'line_total' => (float) $i->item_total,
                    'is_veg'     => (bool) ($i->item['is_veg'] ?? true),
                ]),
                'timeline'      => $order->timeline->map(fn($t) => [
                    'status'  => $t->status,
                    'message' => $t->message,
                    'time'    => $t->created_at?->toISOString(),
                ]),
                'shop_address'  => $order->owner?->restaurant_address,
                'delivery_boy'  => $order->assignment?->boy ? [
                    'name'    => $order->assignment->boy->full_name,
                    'phone'   => $order->assignment->boy->phone_number,
                    'vehicle' => $order->assignment->boy->vehicle_type,
                ] : null,
                'coupon_code'   => $order->coupon?->code,
                'special_notes' => $order->special_instructions,
                'shop_image'    => $shopImg ? asset('storage/' . $shopImg->image_path) : null,
            ]),
        ]);
    }

    // ── Cancel Order ───────────────────────────────────────
    public function cancelOrder(Request $request, int $orderId): JsonResponse
    {
        CustomerIdentity::enforce($request);
        $validator = Validator::make($request->all(), [
            'cancel_reason_id' => 'required|integer|exists:cancel_reasons,id',
            'cancel_remark'    => 'nullable|string|max:500',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'errors' => $validator->errors()], 422);
        }

        DB::beginTransaction();
        try {
            $user = AppUser::whereKey($request->user_id)->lockForUpdate()->firstOrFail();
            $order = Order::whereKey($orderId)->where('user_id', $user->id)->lockForUpdate()->first();
            if (!$order) {
                DB::rollBack();
                return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
            }
            if ($order->status === 'cancelled') {
                DB::rollBack();
                return response()->json(['status' => true, 'message' => 'Order already cancelled.', 'data' => $order]);
            }
            if (in_array($order->status, ['delivered', 'out_for_delivery'])) {
                DB::rollBack();
                return response()->json(['status' => false, 'message' => 'This order can no longer be cancelled.'], 422);
            }
            $order = FulfillmentService::cancel($order->id, [
                'cancel_reason_id'  => $request->cancel_reason_id,
                'cancel_remark'     => $request->cancel_remark,
            ]);
            DB::commit();
            try {
                NotificationService::orderCancelled($order->user_id, $order->id);
            } catch (\Throwable $notificationError) {
                Log::warning('[Order] Cancellation notification failed for #' . $order->id);
            }
            return response()->json(['status' => true, 'message' => 'Order cancelled.', 'data' => $order->load('cancelReason')]);
        } catch (HttpExceptionInterface $e) {
            DB::rollBack();
            return response()->json(['status' => false, 'message' => $e->getMessage()], $e->getStatusCode(), $e->getHeaders());
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('[Order] cancelOrder failed: ' . $e->getMessage());
            return response()->json(['status' => false, 'message' => 'Could not cancel order.'], 500);
        }
    }

    // ── Rate Order ─────────────────────────────────────────
    public function rateOrder(Request $request, int $orderId): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $validator = Validator::make($request->all(), [
            'shop_rating'     => 'required|integer|min:1|max:5',
            'delivery_rating' => 'nullable|integer|min:1|max:5',
            'comment'         => 'nullable|string|max:500',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'errors' => $validator->errors()], 422);
        }

        $order = Order::where('id', $orderId)
            ->where('user_id', $user->id)
            ->where('status', 'delivered')
            ->firstOrFail();

        if ($order->rated_at) {
            return response()->json(['status' => false, 'message' => 'Order already rated.'], 422);
        }

        DB::beginTransaction();
        try {
            $order->update([
                'shop_rating'     => $request->shop_rating,
                'delivery_rating' => $request->delivery_rating,
                'rated_at'        => now(),
            ]);

            ShopReview::updateOrCreate(
                ['order_id' => $orderId, 'user_id' => $user->id],
                ['shop_id' => $order->shop_id, 'rating' => $request->shop_rating, 'comment' => $request->comment]
            );

            DB::commit();
            return response()->json(['status' => true, 'message' => 'Thank you for your feedback!']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['status' => false, 'message' => 'Could not save rating.'], 500);
        }
    }

    // ── Timeline ───────────────────────────────────────────
    public function getOrderTimeline(int $orderId): JsonResponse
    {
        Order::whereKey($orderId)->where('user_id', CustomerIdentity::enforce(request()))->firstOrFail();
        $timeline = DeliveryTimeline::where('order_id', $orderId)->orderBy('created_at')->get();
        return response()->json(['status' => true, 'data' => $timeline]);
    }

    // ── Cancel Reasons ─────────────────────────────────────
    public function getCancelReasons(): JsonResponse
    {
        $reasons = CancelReason::select('id', 'reason')->orderBy('id')->get();
        return response()->json(['status' => true, 'data' => $reasons]);
    }

    // ── Reorder ────────────────────────────────────────────
    public function reorder(Request $request, int $orderId): JsonResponse
    {
        CustomerIdentity::enforce($request);
        $user = $request->user();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'Unauthenticated.'], 401);
        }

        return DB::transaction(function () use ($user, $orderId) {
            AppUser::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $order = Order::with('items')->whereKey($orderId)->where('user_id', $user->id)->firstOrFail();
            if (CartItem::where('user_id', $user->id)->where('owner_id', '!=', $order->shop_id)->exists()) {
                return response()->json(['status' => false, 'code' => 'DIFFERENT_SHOP', 'message' => 'Clear your other-shop cart before reordering.'], 409);
            }
            $pricing = new CartPricingService;
            $rows = [];
            foreach ($order->items as $oi) {
                $item = Item::whereKey($oi->item_id)->where('shop_id', $order->shop_id)->first();
                if (!$item) {
                    throw ValidationException::withMessages(['item_id' => 'An ordered item is no longer available.']);
                }
                $variant = $pricing->variant($item, $oi->variant_id);
                $line = $pricing->line($item, $variant, $oi->quantity);
                $rows[] = [
                    'user_id' => $user->id, 'owner_id' => $order->shop_id,
                    'item_id' => $item->id, 'variant_id' => $variant?->id,
                    'quantity' => $oi->quantity, 'price' => $line['mrp'],
                    'offer_price' => $line['unit_price'], 'item_name' => $item->item_name,
                    'variant_label' => $variant?->label,
                ];
            }
            CartItem::where('user_id', $user->id)->delete();
            foreach ($rows as $row) {
                CartItem::create($row);
            }
            return response()->json(['status' => true, 'message' => 'Items from this order added to your cart at current prices.']);
        });
    }
}
