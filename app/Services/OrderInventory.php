<?php

namespace App\Services;

use App\Models\Item;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

class OrderInventory
{
    public static function release(int $orderId): void
    {
        DB::transaction(function () use ($orderId) {
            $order = Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
            if ($order->status !== 'cancelled') {
                return;
            }
            foreach ($order->items()->orderBy('item_id')->orderBy('id')->get() as $line) {
                $snapshot = $line->item ?? [];
                if (!($snapshot['inventory_reserved'] ?? false)) {
                    continue;
                }
                $item = Item::withTrashed()->whereKey($line->item_id)->lockForUpdate()->first();
                $item?->increment('stock_quantity', $line->quantity);
                $snapshot['inventory_reserved'] = false;
                $line->update(['item' => $snapshot]);
            }
        });
    }
}
