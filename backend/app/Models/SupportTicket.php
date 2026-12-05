<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupportTicket extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'kind',
        'requester_type',
        'requester_user_id',
        'booking_id',
        'linked_dispute_id',
        'source_ticket_id',
        'topic',
        'subject',
        'status',
        'assigned_platform_user_id',
        'assigned_tenant_user_id',
        'tenant_chat_last_read_message_id',
        'resolution',
        'resolved_by_platform_user_id',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'immutable_datetime',
        ];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_user_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function dispute(): BelongsTo
    {
        return $this->belongsTo(Dispute::class, 'linked_dispute_id');
    }

    public function sourceTicket(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_ticket_id');
    }

    public function assignedOperator(): BelongsTo
    {
        return $this->belongsTo(PlatformUser::class, 'assigned_platform_user_id');
    }

    public function assignedTenantUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_tenant_user_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class, 'ticket_id');
    }

    public function unreadMessages(): HasMany
    {
        return $this->messages()
            ->where('sender_type', 'platform_user')
            ->whereNull('requester_read_at');
    }
}
