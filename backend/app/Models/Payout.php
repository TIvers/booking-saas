<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PayoutStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payout extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'payment_id',
        'payment_account_id',
        'amount_cents',
        'recipient_id',
        'provider_payout_id',
        'idempotency_key',
        'status',
        'retry_count',
        'next_retry_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'recipient_id' => 'encrypted',
            'status' => PayoutStatus::class,
            'retry_count' => 'integer',
            'next_retry_at' => 'immutable_datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class);
    }
}
