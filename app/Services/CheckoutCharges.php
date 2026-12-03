<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Support\Facades\DB;

class CheckoutCharges
{
    public function delivery(float $distance, float $subtotal): float
    {
        $rule = DB::table('delivery_charges')->where('status', 1)
            ->where('min_distance', '<=', $distance)
            ->where(fn ($q) => $q->whereNull('max_distance')->orWhere('max_distance', '>=', $distance))
            ->orderByDesc('priority')->orderBy('id')->first();
        $threshold = $rule?->free_above_amount ?? AppSetting::get('free_delivery_above', 199);
        if ($threshold !== null && $subtotal >= (float) $threshold) {
            return 0.0;
        }
        return round(max(0, (float) ($rule?->charge_amount ?? AppSetting::get('delivery_base_charge', 30))), 2);
    }

    public function platform(float $subtotal): object
    {
        return DB::table('platform_fees')->where('status', 1)
            ->where(fn ($q) => $q->whereNull('min_order_amount')->orWhere('min_order_amount', '<=', $subtotal))
            ->where(fn ($q) => $q->whereNull('max_order_amount')->orWhere('max_order_amount', '>=', $subtotal))
            ->orderByDesc('priority')->orderBy('id')->first()
            ?? (object) ['handling_fee' => 0, 'packing_fee' => 0];
    }
}
