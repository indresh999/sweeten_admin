<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemVariant;
use Illuminate\Validation\ValidationException;

class CartPricingService
{
    public function discountShares(array $amounts, float $discount): array
    {
        $cents = array_map(fn ($amount) => max(0, (int) round($amount * 100)), $amounts);
        $total = array_sum($cents);
        $remaining = min($total, max(0, (int) round($discount * 100)));
        $shares = [];
        foreach ($cents as $key => $amount) {
            $shares[$key] = $total > 0 ? (int) floor($remaining * $amount / $total) : 0;
        }
        $remaining -= array_sum($shares);
        foreach ($cents as $key => $amount) {
            if ($remaining > 0 && $shares[$key] < $amount) {
                $shares[$key]++;
                $remaining--;
            }
        }
        return array_map(fn ($amount) => $amount / 100, $shares);
    }

    public function variant(Item $item, ?int $variantId, bool $lock = false): ?ItemVariant
    {
        $query = $item->allVariants()->where('status', 'active');
        if ($lock) {
            $query->lockForUpdate();
        }
        $variant = $variantId
            ? $query->where('id', $variantId)->first()
            : $query->orderByDesc('is_default')->orderBy('id')->first();
        if ($variantId && !$variant) {
            throw ValidationException::withMessages(['variant_id' => 'The selected variant is unavailable for this item.']);
        }
        if (!$variant && $item->allVariants()->exists()) {
            throw ValidationException::withMessages(['variant_id' => 'This item has no available variants.']);
        }
        return $variant;
    }

    public function line(Item $item, ?ItemVariant $variant, int $quantity): array
    {
        $minimum = max(1, (int) $item->min_quantity, (int) ($variant?->min_quantity ?? 1));
        $maximum = min(50, (int) ($item->max_quantity ?? 50));
        if ($item->status !== 'active' || $quantity < $minimum || $quantity > $maximum) {
            throw ValidationException::withMessages(['quantity' => "Quantity must be between {$minimum} and {$maximum} for an available item."]);
        }
        $mrp = (float) ($variant?->price ?? $item->price);
        $price = (float) ($variant ? ($variant->offer_price ?? $variant->price) : ($item->offer_price ?? $item->price));
        $gst = (float) ($variant?->gst_percent ?? $item->gst_percent ?? 0);
        $cess = (float) ($item->cess_percent ?? 0);
        if ($price < 0 || $mrp < 0 || $price > $mrp || $gst < 0 || $cess < 0) {
            throw ValidationException::withMessages(['item_id' => 'This item has invalid pricing.']);
        }
        $gross = round($price * $quantity, 2);
        $rate = $gst + $cess;
        $tax = round($item->is_tax_inclusive ? $gross * $rate / (100 + $rate) : $gross * $rate / 100, 2);
        return [
            'mrp' => $mrp, 'unit_price' => $price, 'gst_percent' => $gst,
            'tax_percent' => $rate, 'gst_amount' => $tax,
            'line_total' => $item->is_tax_inclusive ? round($gross - $tax, 2) : $gross,
        ];
    }
}
