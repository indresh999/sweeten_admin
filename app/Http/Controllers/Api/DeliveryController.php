<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use App\Models\Order;
use App\Models\DeliveryBoy;
use App\Models\DeliveryAssignment;
use App\Models\DeliveryTimeline;
use App\Models\DeliveryEarning;
use App\Models\DeliveryRejectReason;
use App\Models\AppSetting;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Mail;
use App\Mail\DeliveryOrderAssignedMail;
use App\Mail\DeliveryOrderDeliveredMail;

class DeliveryController extends Controller
{
    private function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r    = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a    = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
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

    /**
     * Find nearest online, verified delivery boy with capacity.
     * Excludes IDs in $excludeIds array.
     */
    private function findNearestBoy(Order $order, array $excludeIds = []): ?DeliveryBoy
    {
        $maxRadius = (float) AppSetting::get('delivery_max_boy_radius_km', 15);

        return DeliveryBoy::selectRaw(
            '*, (6371 * acos(cos(radians(?)) * cos(radians(latitude)) * cos(radians(longitude) - radians(?)) + sin(radians(?)) * sin(radians(latitude)))) AS distance',
            [$order->lat, $order->lng, $order->lat]
        )
        ->where('status', 'online')
        ->where('is_verified', 1)
        ->whereColumn('current_active_orders', '<', 'max_active_orders')
        ->when(!empty($excludeIds), fn($q) => $q->whereNotIn('id', $excludeIds))
        ->having('distance', '<=', $maxRadius)
        ->orderBy('distance')
        ->first();
    }

    /**
     * Find next available boy and assign (cascade on reject).
     * Returns the new boy if assigned, null otherwise.
     */
    private function cascadeAssign(
        Order $order,
        DeliveryAssignment $currentAssignment,
        int $excludeBoyId
    ): ?DeliveryBoy {
        // Collect all previously attempted boy IDs for this order
        $attemptedIds = DeliveryAssignment::where('order_id', $order->id)
            ->whereNotNull('delivery_boy_id')
            ->pluck('delivery_boy_id')
            ->unique()
            ->values()
            ->toArray();

        // Always exclude the current rejecting boy + all previously tried
        $excludeIds = array_unique(array_merge($attemptedIds, [$excludeBoyId]));

        $newBoy = $this->findNearestBoy($order, $excludeIds);

        if ($newBoy) {
            $currentAssignment = \App\Services\FulfillmentService::assign($order->id, $newBoy->id);

            $attemptNum = $currentAssignment->attempts;
            $this->addTimeline(
                $order->id,
                'assigned',
                "Reassigned to {$newBoy->full_name} (attempt #{$attemptNum})"
            );

            // Notify the new boy
            NotificationService::send(
                $newBoy->id,
                'New Order Assignment! 🛵',
                "You have a new delivery order (Order #{$order->id}). Tap to accept or reject.",
                'delivery_order',
                'order',
                $order->id,
                'delivery_boy'
            );

            // Email notification (best-effort)
            try {
                $shopName = $order->owner->restaurant_name ?? 'Shop';
                Mail::to($newBoy->email)->send(new DeliveryOrderAssignedMail(
                    $newBoy->full_name,
                    $order->id,
                    $shopName,
                    $order->address_line ?? '',
                    (float) $order->final_amount
                ));
            } catch (\Exception $e) {
                Log::error('[Delivery] Reassignment email failed: ' . $e->getMessage());
            }

            return $newBoy;
        }

        return null;
    }

    // ── Get Reject Reasons ────────────────────────────────
    public function getRejectReasons(): JsonResponse
    {
        $reasons = DeliveryRejectReason::active()
            ->orderBy('sort_order')
            ->get(['id', 'reason']);

        return response()->json(['status' => true, 'data' => $reasons]);
    }

    // ── Auto Assign ────────────────────────────────────────
    public function autoAssign(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|exists:orders,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'errors' => $validator->errors()], 422);
        }

        $order = Order::findOrFail($request->order_id);
        $boy   = $this->findNearestBoy($order);

        if (!$boy) {
            return response()->json(['status' => false, 'message' => 'No available delivery partner found nearby.'], 404);
        }

        $assignment = \App\Services\FulfillmentService::assign($order->id, $boy->id);
        $this->addTimeline($order->id, 'assigned', "Delivery partner {$boy->full_name} assigned");

        // Notify via DB notification
        NotificationService::send(
            $boy->id,
            'New Order Assignment! 🛵',
            "You have a new delivery order (Order #{$order->id}). Tap to accept or reject.",
            'delivery_order',
            'order',
            $order->id,
            'delivery_boy'
        );

        // Email notification
        try {
            $shopName = $order->owner->restaurant_name ?? 'Shop';
            Mail::to($boy->email)->send(new DeliveryOrderAssignedMail(
                $boy->full_name,
                $order->id,
                $shopName,
                $order->address_line ?? '',
                (float) $order->final_amount
            ));
        } catch (\Exception $e) {
            Log::error('[Delivery] Order assigned email failed: ' . $e->getMessage());
        }

        // Notify vendor
        NotificationService::send(
            $order->shop_id ?? 0,
            'Delivery Partner Assigned',
            "Delivery partner {$boy->full_name} has been assigned to Order #{$order->id}.",
            'order',
            'order',
            $order->id,
            'shop_owner'
        );

        return response()->json([
            'status'     => true,
            'message'    => 'Delivery partner assigned.',
            'assignment' => $assignment->load('boy'),
        ], 201);
    }

    // ── Manual Assign ──────────────────────────────────────
    public function manualAssign(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id'         => 'required|exists:orders,id',
            'delivery_boy_id'  => 'required|exists:delivery_boys,id',
            'expected_minutes' => 'nullable|integer|min:5|max:180',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'errors' => $validator->errors()], 422);
        }

        $order = Order::findOrFail($request->order_id);
        $boy   = DeliveryBoy::findOrFail($request->delivery_boy_id);

        $assignment = \App\Services\FulfillmentService::assign($order->id, $boy->id, (int) ($request->expected_minutes ?? 45));
        $this->addTimeline($order->id, 'assigned', "Manually assigned to {$boy->full_name}");

        // Notify boy
        NotificationService::send(
            $boy->id,
            'New Order Assignment! 🛵',
            "You have a new delivery order (Order #{$order->id}). Tap to accept or reject.",
            'delivery_order',
            'order',
            $order->id,
            'delivery_boy'
        );

        return response()->json([
            'status'     => true,
            'message'    => 'Assigned successfully.',
            'assignment' => $assignment->load('boy'),
        ], 201);
    }

    // ── Accept ─────────────────────────────────────────────
    public function accept(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|exists:orders,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'errors' => $validator->errors()], 422);
        }

        return $this->transition($request, 'accepted');
    }

    // ── Reject ─────────────────────────────────────────────
    public function reject(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id'          => 'required|exists:orders,id',
            'reject_reason_id'  => 'required|exists:delivery_reject_reasons,id',
            'reject_remark'     => 'nullable|string|max:500',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'errors' => $validator->errors()], 422);
        }

        // Reassignment is an explicit admin operation; do not mutate another assignment
        // outside the order lock or send external notifications inside a transaction.
        return $this->transition($request, 'rejected');
    }

    // ── Picked Up ──────────────────────────────────────────
    public function picked(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|exists:orders,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'errors' => $validator->errors()], 422);
        }

        return $this->transition($request, 'picked');
    }

    // ── Delivered ──────────────────────────────────────────
    public function delivered(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|exists:orders,id',
            'notes'    => 'nullable|string|max:500',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'errors' => $validator->errors()], 422);
        }

        return $this->transition($request, 'delivered');
    }

    private function transition(Request $request, string $status): JsonResponse
    {
        abort_unless($request->user() instanceof DeliveryBoy, 403, 'Courier authentication required.');
        $order = \App\Services\FulfillmentService::transition((int) $request->order_id, $status, (int) $request->user()->id, null, $request->only(['reject_reason_id', 'reject_remark']));
        try {
            match ($status) {
                'accepted' => NotificationService::orderConfirmed($order->user_id, $order->id),
                'picked' => NotificationService::orderOutForDelivery($order->user_id, $order->id),
                'delivered' => NotificationService::orderDelivered($order->user_id, $order->id),
                default => null,
            };
        } catch (\Throwable $e) {
            Log::warning('[Delivery] Post-commit notification failed: ' . $e->getMessage());
        }
        return response()->json(['status' => true, 'message' => 'Order ' . $status . '.', 'reassigned' => false]);
    }

    // ── Timeline ───────────────────────────────────────────
    public function timeline(int $orderId): JsonResponse
    {
        $boy = request()->user();
        abort_unless($boy instanceof DeliveryBoy && DeliveryAssignment::where('order_id', $orderId)->where('delivery_boy_id', $boy->id)->exists(), 403, 'Not your assignment.');
        $timeline = DeliveryTimeline::where('order_id', $orderId)->orderBy('created_at')->get();
        return response()->json(['status' => true, 'data' => $timeline]);
    }

    // ── Order Tracking (Customer view) ─────────────────────
    public function orderTracking(int $orderId): JsonResponse
    {
        $user = request()->user();
        abort_unless($user instanceof \App\Models\AppUser, 403, 'Customer authentication required.');
        $order = Order::with([
            'owner:shop_id,restaurant_name,restaurant_address,latitude,longitude',
            'items',
            'assignment.boy:id,full_name,phone_number,vehicle_type,latitude,longitude',
        ])->where('user_id', $user->id)->findOrFail($orderId);

        $timeline = DeliveryTimeline::where('order_id', $orderId)->orderBy('created_at')->get();

        return response()->json([
            'status' => true,
            'data'   => [
                'order_id'          => $order->id,
                'order_status'      => $order->status,
                'payment_method'    => $order->payment_method,
                'payment_status'    => $order->payment_status,
                'expected_delivery' => $order->expected_delivery_at,
                'shop'              => $order->owner,
                'delivery_partner'  => optional($order->assignment)->boy,
                'timeline'          => $timeline,
                'items_count'       => $order->items->count(),
                'final_amount'      => $order->final_amount,
                'address'           => [
                    'label'        => $order->address_label,
                    'address_line' => $order->address_line,
                    'city'         => $order->city,
                    'state'        => $order->state,
                    'pincode'      => $order->pincode,
                ],
            ],
        ]);
    }

    // ── Order Status (lightweight poll) ────────────────────
    public function getOrderStatus(int $orderId): JsonResponse
    {
        $user = request()->user();
        abort_unless($user instanceof \App\Models\AppUser, 403, 'Customer authentication required.');
        $order = Order::select('id', 'status', 'payment_status', 'expected_delivery_at', 'updated_at')
            ->where('user_id', $user->id)->findOrFail($orderId);
        return response()->json(['status' => true, 'data' => $order]);
    }

    // ── Pending Assignment (poll for new order) ────────────
    public function pendingAssignment(Request $request): JsonResponse
    {
        abort_unless($request->user() instanceof DeliveryBoy, 403, 'Courier authentication required.');
        $boyId = $request->user()->id;
        $boy = DeliveryBoy::find($boyId);

        if ($boy && $boy->has_pending_submission) {
            return response()->json([
                'status'       => true,
                'data'         => null,
                'blocked'      => true,
                'block_reason' => 'You have a pending payment submission. Please wait for admin approval before accepting new orders.',
            ]);
        }

        $assignment = DeliveryAssignment::with([
            'order:id,status,final_amount,address_line,city,lat,lng',
            'order.owner:shop_id,restaurant_name,restaurant_address,latitude,longitude',
            'order.items:id,order_id,item_name,qty,price',
        ])
        ->where('delivery_boy_id', $boyId)
        ->where('status', 'assigned')
        ->latest()
        ->first();

        if (!$assignment) {
            return response()->json(['status' => true, 'data' => null]);
        }

        return response()->json(['status' => true, 'data' => $assignment]);
    }

    // ── Delivery Boy's Orders ──────────────────────────────
    public function deliveryBoyOrders(Request $request): JsonResponse
    {
        abort_unless($request->user() instanceof DeliveryBoy, 403, 'Courier authentication required.');
        $boyId = $request->user()->id;

        $assignments = DeliveryAssignment::with([
            'order:id,status,final_amount,address_line,city',
            'order.owner:shop_id,restaurant_name,restaurant_address',
        ])
        ->where('delivery_boy_id', $boyId)
        ->when($request->status, fn($q) => $q->where('status', $request->status))
        ->orderByDesc('id')
        ->paginate(15);

        return response()->json(['status' => true, 'data' => $assignments]);
    }

    // ── Delivery Boy Earnings ──────────────────────────────
    public function deliveryBoyEarnings(Request $request): JsonResponse
    {
        abort_unless($request->user() instanceof DeliveryBoy, 403, 'Courier authentication required.');
        $boyId  = $request->user()->id;
        $period = $request->get('period', 'today');

        $query = DeliveryEarning::where('delivery_boy_id', $boyId);

        match ($period) {
            'week'  => $query->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]),
            'month' => $query->whereMonth('created_at', now()->month)->whereYear('created_at', now()->year),
            default => $query->whereDate('created_at', today()),
        };

        $earnings = $query->orderByDesc('created_at')->get();
        $allTime  = DeliveryEarning::where('delivery_boy_id', $boyId);

        return response()->json([
            'status' => true,
            'data'   => [
                'period'          => $period,
                'total_earned'    => $earnings->sum('net_earning'),
                'total_orders'    => $earnings->count(),
                'pending_payout'  => $earnings->where('is_paid', false)->sum('net_earning'),
                'all_time_earned' => (clone $allTime)->sum('net_earning'),
                'all_time_orders' => (clone $allTime)->count(),
                'transactions'    => $earnings,
            ],
        ]);
    }
}
