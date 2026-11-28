<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'booking_id',
        'payment_account_id',
        'provider',
        'provider_payment_id',
        'idempotency_key',
        'deal_id',
        'status',
        'amount_cents',
        'platform_fee_cents',
        'refunded_cents',
        'refund_pending_cents',
        'currency',
        'hold_until',
        'released_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'amount_cents' => 'integer',
            'platform_fee_cents' => 'integer',
            'refunded_cents' => 'integer',
            'refund_pending_cents' => 'integer',
            'hold_until' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class);
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class);
    }

    public function disputes(): HasMany
    {
        return $this->hasMany(Dispute::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(PaymentEvent::class);
    }
}
