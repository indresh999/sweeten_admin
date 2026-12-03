<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\Order;
use App\Models\DeliveryAssignment;
use App\Models\DeliveryTimeline;
use App\Models\CancelReason;
use App\Services\NotificationService;

class CancelUnassignedOrders extends Command
{
    protected $signature = 'orders:cancel-unassigned {--dry-run}';
    protected $description = 'Auto-cancel orders not accepted by any delivery boy within the configured timeout';

    public function handle(): int
    {
        $timeoutMinutes = 180; // default 3 hours
        try {
            $setting = DB::table('app_settings')->where('key', 'delivery_order_timeout_minutes')->value('value');
            if ($setting) $timeoutMinutes = (int) $setting;
        } catch (\Exception $e) {
            // Table may not exist — use default
        }

        $timeoutMinutes = max(1, $timeoutMinutes);
        $cutoff = now()->subMinutes($timeoutMinutes);

        // Find assignments that are still 'assigned' and were assigned before the cutoff
        $staleAssignments = DeliveryAssignment::where('status', 'assigned')
            ->whereNotNull('assigned_at')
            ->where('assigned_at', '<=', $cutoff)
            ->with('order')
            ->get();

        if ($staleAssignments->isEmpty()) {
            $this->info('No unassigned orders past timeout.');
            return self::SUCCESS;
        }

        $cancelReasonId = CancelReason::where('reason', 'like', '%delivery%unavailable%')
            ->orWhere('reason', 'like', '%no delivery%')
            ->value('id') ?? CancelReason::query()->value('id');

        foreach ($staleAssignments as $assignment) {
            $order = $assignment->order;
            if (!$order || in_array($order->status, ['cancelled', 'delivered'])) {
                continue;
            }

            if ($this->option('dry-run')) {
                $this->info("[DRY RUN] Would cancel Order #{$order->id} (assigned at {$assignment->assigned_at})");
                continue;
            }

            try {
                $cancelled = \App\Services\FulfillmentService::cancel($order->id, [
                    'cancel_reason_id' => $cancelReasonId,
                    'cancel_remark'    => "No delivery partner accepted within {$timeoutMinutes} minutes. Order auto-cancelled.",
                ], null, $cutoff);
                if (!$cancelled) {
                    continue; // Assignment changed since the initial scan.
                }
                try {
                    NotificationService::orderCancelled($order->user_id, $order->id);
                } catch (\Throwable $notificationError) {
                    Log::warning('[Order] Auto-cancel notification failed for #' . $order->id);
                }
                $this->info("Cancelled Order #{$order->id}");
                Log::info("[Order] Auto-cancelled Order #{$order->id} - no delivery partner within {$timeoutMinutes} min");
            } catch (\Exception $e) {
                $this->error("Failed to cancel Order #{$order->id}: {$e->getMessage()}");
                Log::error("[Order] Auto-cancel failed for Order #{$order->id}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
