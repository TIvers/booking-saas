<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentEvent extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'payment_id',
        'provider',
        'provider_event_id',
        'idempotency_key',
        'event_type',
        'actor_user_id',
        'actor_platform_user_id',
        'metadata',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'processed_at' => 'immutable_datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function platformActor(): BelongsTo
    {
        return $this->belongsTo(PlatformUser::class, 'actor_platform_user_id');
    }
}
