<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentAccountStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentAccount extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'legal_entity_type',
        'recipient_id',
        'payout_token',
        'status',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'recipient_id' => 'encrypted',
            'payout_token' => 'encrypted',
            'status' => PaymentAccountStatus::class,
        ];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class);
    }
}
