<?php

namespace App\Services;

use App\Models\{DeliveryBoy, DeliveryCashSubmission};
use Illuminate\Support\Facades\DB;

class FulfillmentCashService
{
    public static function verify(int $id, string $action, ?string $notes = null): DeliveryCashSubmission
    {
        abort_unless(in_array($action, ['approved', 'rejected']), 422, 'Invalid verification action.');
        return DB::transaction(function () use ($id, $action, $notes) {
            $boyId = DeliveryCashSubmission::findOrFail($id)->delivery_boy_id;
            $boy = DeliveryBoy::whereKey($boyId)->lockForUpdate()->firstOrFail();
            $submission = DeliveryCashSubmission::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($submission->status !== 'pending') {
                abort_unless($submission->status === $action, 409, 'Submission already verified.');
                return $submission;
            }
            abort_if((float) $submission->amount <= 0, 409, 'Invalid cash submission amount.');
            // submitCash reserves cash by subtracting it. Rejected proof must restore debt.
            if ($action === 'rejected') {
                $boy->increment('wallet_collected', (float) $submission->amount);
            }
            $submission->update(['status' => $action, 'admin_notes' => $notes, 'verified_at' => now()]);
            $boy->update(['has_pending_submission' => DeliveryCashSubmission::where('delivery_boy_id', $boyId)->where('status', 'pending')->exists()]);
            return $submission;
        }, 3);
    }
}
