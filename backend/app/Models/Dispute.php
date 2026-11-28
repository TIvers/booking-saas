<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DisputeStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Dispute extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'payment_id',
        'opened_by',
        'reason',
        'status',
        'decision',
        'decided_by',
        'decided_by_platform_user_id',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => DisputeStatus::class,
            'decided_at' => 'immutable_datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function platformDecider(): BelongsTo
    {
        return $this->belongsTo(PlatformUser::class, 'decided_by_platform_user_id');
    }
}
