<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Wallet extends Model
{
    protected $table    = 'wallets';
    protected $fillable = ['user_id', 'balance'];
    protected $casts    = ['balance' => 'decimal:2'];

    public function user()
    {
        return $this->belongsTo(AppUser::class, 'user_id');
    }

    public function credit(float $amount, string $note = '', string $type = 'credit', ?int $refId = null): void
    {
        $this->transact($amount, $note, $type, $refId, false);
    }

    public function debit(float $amount, string $note = '', string $type = 'debit', ?int $refId = null): void
    {
        $this->transact($amount, $note, $type, $refId, true);
    }

    private function transact(float $amount, string $note, string $referenceType, ?int $refId, bool $debit): void
    {
        if (!is_finite($amount) || round($amount, 2) <= 0) {
            throw new \InvalidArgumentException('Wallet amount must be positive.');
        }
        $amount = round($amount, 2);
        DB::transaction(function () use ($amount, $note, $referenceType, $refId, $debit) {
            $wallet = static::whereKey($this->id)->lockForUpdate()->firstOrFail();
            // All order refund entry points share this wallet lock and ledger identity.
            if (!$debit && $referenceType === 'order_refund' && $refId !== null
                && WalletTransaction::where('user_id', $wallet->user_id)->where('type', 'credit')
                    ->where('reference_type', $referenceType)->where('reference_id', $refId)->exists()) {
                return;
            }
            if ($debit && (float) $wallet->balance < $amount) {
                throw new \RuntimeException('Insufficient wallet balance.');
            }
            $wallet->balance = round((float) $wallet->balance + ($debit ? -$amount : $amount), 2);
            $wallet->save();
            WalletTransaction::create([
                'wallet_id' => $wallet->id, 'user_id' => $wallet->user_id,
                'amount' => $amount, 'type' => $debit ? 'debit' : 'credit',
                'note' => $note, 'description' => $note,
                'reference_type' => $referenceType, 'reference_id' => $refId,
                'balance_after' => $wallet->balance,
            ]);
            $this->balance = $wallet->balance;
        });
    }
}
