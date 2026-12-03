<?php

namespace App\Services;

use App\Models\{AppSetting, DeliveryAssignment, DeliveryBoy, DeliveryEarning, DeliveryTimeline, Order, Wallet};
use Illuminate\Support\Facades\DB;

/** All fulfillment writers serialize on the order, then assignment, then money rows. */
class FulfillmentService
{
    public static function payable(Order $order): void
    {
        abort_if((float) $order->final_amount < 0, 409, 'Invalid order balance.');
        abort_if(in_array($order->payment_status, ['refunded', 'failed']), 409, 'Payment is not eligible for fulfillment.');
        // There is no trusted online capture verification integration in this application.
        abort_unless(in_array($order->payment_method, ['cod', 'wallet']), 409, 'Online fulfillment requires verified payment integration.');
        abort_if($order->payment_method === 'wallet' && $order->payment_status !== 'paid', 409, 'Wallet payment is not complete.');
    }

    public static function cancel(int $id, array $attributes = [], ?int $shopId = null, $cutoff = null): ?Order
    {
        return DB::transaction(function () use ($id, $attributes, $shopId, $cutoff) {
            $order = Order::whereKey($id)->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))->lockForUpdate()->firstOrFail();
            $assignment = DeliveryAssignment::where('order_id', $id)->lockForUpdate()->first();
            if ($cutoff !== null && (!$assignment || $assignment->status !== 'assigned' || !$assignment->assigned_at || $assignment->assigned_at->gt($cutoff))) {
                return null;
            }
            if ($order->status === 'cancelled') {
                return $order;
            }
            abort_unless(in_array($order->status, ['pending', 'confirmed', 'preparing']), 409, 'Order can no longer be cancelled.');
            abort_if($assignment && in_array($assignment->status, ['picked', 'delivered']), 409, 'Order has already been picked up.');
            abort_if(!in_array($order->payment_method, ['cod', 'wallet']) && (!in_array($order->payment_status, ['pending', 'unpaid', 'failed']) || $order->payment_reference), 409, 'Captured or unverified online payments require a real refund integration; cancellation blocked.');

            $order->fill(array_intersect_key($attributes, array_flip(['cancel_reason_id', 'cancel_remark'])));
            $order->status = 'cancelled';
            // Release snapshot inventory before locking the wallet, matching checkout's
            // inventory -> wallet order. All of this rolls back if refunding fails.
            $order->save();
            if ((float) $order->wallet_used > 0) {
                // A charged wallet must already exist. Do not create one or acquire a
                // user lock after the order (customer cancellation locks user first).
                $wallet = Wallet::where('user_id', $order->user_id)->lockForUpdate()->firstOrFail();
                $wallet->credit((float) $order->wallet_used, 'Refund for Order #' . $id, 'order_refund', $id);
                if ($order->payment_method === 'wallet' || (float) $order->final_amount === 0.0) {
                    $order->payment_status = 'refunded';
                }
            }
            if ($assignment && $assignment->status !== 'cancelled') {
                if ($assignment->delivery_boy_id && $assignment->status !== 'rejected') {
                    DeliveryBoy::whereKey($assignment->delivery_boy_id)->where('current_active_orders', '>', 0)->decrement('current_active_orders');
                }
                $assignment->update(['status' => 'cancelled']);
            }
            $order->save();
            self::timeline($id, 'cancelled', 'Order cancelled; wallet and reserved stock released.');
            return $order;
        }, 3);
    }

    public static function transition(int $id, string $target, ?int $boyId = null, ?int $shopId = null, array $meta = []): Order
    {
        return DB::transaction(function () use ($id, $target, $boyId, $shopId, $meta) {
            $order = Order::whereKey($id)->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))->lockForUpdate()->firstOrFail();
            $assignment = DeliveryAssignment::where('order_id', $id)->lockForUpdate()->first();
            if ($boyId !== null) {
                abort_unless($assignment && (int) $assignment->delivery_boy_id === $boyId, 403, 'Not your assignment.');
            }
            abort_if($order->status === 'cancelled', 409, 'Cancelled orders are terminal.');
            if ($order->status === 'delivered') {
                abort_unless($boyId !== null && $target === 'delivered' && $assignment->status === 'delivered', 409, 'Delivered orders are terminal.');
                return $order; // No repeated earning, cash collection, or capacity decrement.
            }
            self::payable($order);
            if ($boyId === null) {
                $previous = ['confirmed' => 'pending', 'preparing' => 'confirmed', 'out_for_delivery' => 'preparing'];
                abort_unless(isset($previous[$target]), 409, 'Completion must be performed by the assigned courier.');
                if ($order->status === $target) {
                    return $order;
                }
                abort_unless($order->status === $previous[$target], 409, 'Invalid order transition.');
                $order->update(['status' => $target]);
            } else {
                $boy = DeliveryBoy::whereKey($boyId)->lockForUpdate()->firstOrFail();
                abort_unless(in_array($order->status, ['pending', 'confirmed', 'preparing', 'out_for_delivery']), 409, 'Invalid order state.');
                $previous = ['accepted' => 'assigned', 'picked' => 'accepted', 'delivered' => 'picked', 'rejected' => 'assigned'];
                abort_unless(isset($previous[$target]), 409, 'Invalid assignment transition.');
                if ($assignment->status === $target) {
                    return $order;
                }
                abort_unless($assignment->status === $previous[$target], 409, 'Invalid assignment transition.');
                abort_if($target === 'accepted' && $boy->has_pending_submission, 409, 'Pending cash submission.');
                if ($target === 'delivered') {
                    abort_unless($order->status === 'out_for_delivery', 409, 'Order is not out for delivery.');
                    abort_if(DeliveryEarning::where('order_id', $id)->exists(), 409, 'Order already has settlement; manual reconciliation required.');
                    $order->status = 'delivered';
                    if ($order->payment_method === 'cod') {
                        $order->payment_status = 'paid';
                        $boy->increment('wallet_collected', (float) $order->final_amount);
                    }
                    $earning = (float) AppSetting::get('delivery_earn_per_order', 30);
                    abort_if($earning < 0, 409, 'Invalid earning configuration.');
                    DeliveryEarning::create(['delivery_boy_id' => $boyId, 'order_id' => $id, 'base_earning' => $earning, 'net_earning' => $earning, 'is_paid' => false]);
                } elseif ($target === 'picked') {
                    abort_unless(in_array($order->status, ['confirmed', 'preparing', 'out_for_delivery']), 409, 'Order is not ready for pickup.');
                    $order->status = 'out_for_delivery';
                } elseif ($target === 'accepted' && $order->status === 'pending') {
                    $order->status = 'confirmed';
                }
                if (in_array($target, ['delivered', 'rejected']) && $boy->current_active_orders > 0) {
                    $boy->decrement('current_active_orders');
                }
                $attributes = ['status' => $target, $target . '_at' => now()];
                if ($target === 'rejected') {
                    $attributes += array_intersect_key($meta, array_flip(['reject_reason_id', 'reject_remark']));
                }
                $assignment->update($attributes);
                $order->save();
            }
            self::timeline($id, $target, 'Fulfillment status: ' . $target);
            return $order;
        }, 3);
    }

    public static function assign(int $id, int $boyId, int $minutes = 45): DeliveryAssignment
    {
        return DB::transaction(function () use ($id, $boyId, $minutes) {
            $order = Order::whereKey($id)->lockForUpdate()->firstOrFail();
            $assignment = DeliveryAssignment::where('order_id', $id)->lockForUpdate()->first();
            abort_unless(in_array($order->status, ['pending', 'confirmed', 'preparing', 'out_for_delivery']), 409, 'Terminal order cannot be assigned.');
            self::payable($order);
            abort_if($assignment && $assignment->status !== 'rejected', 409, 'Existing assignment cannot be overwritten.');
            $boy = DeliveryBoy::whereKey($boyId)->lockForUpdate()->firstOrFail();
            abort_unless($boy->status === 'online' && $boy->is_verified && !$boy->has_pending_submission && $boy->current_active_orders < $boy->max_active_orders, 409, 'Courier unavailable.');
            $assignment = DeliveryAssignment::updateOrCreate(['order_id' => $id], [
                'delivery_boy_id' => $boyId, 'status' => 'assigned', 'assigned_at' => now(),
                'accepted_at' => null, 'picked_at' => null, 'delivered_at' => null, 'rejected_at' => null,
                'expected_delivery' => now()->addMinutes($minutes), 'attempts' => ($assignment->attempts ?? 0) + 1,
            ]);
            $boy->increment('current_active_orders');
            self::timeline($id, 'assigned', 'Delivery partner assigned.');
            return $assignment;
        }, 3);
    }

    private static function timeline(int $id, string $status, string $message): void
    {
        DeliveryTimeline::create(['order_id' => $id, 'status' => $status, 'message' => $message, 'created_at' => now()]);
    }
}
