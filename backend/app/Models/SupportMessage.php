<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupportMessage extends Model
{
    use BelongsToTenant;

    protected static function booted(): void
    {
        static::creating(function (SupportMessage $message): void {
            if ($message->sender_type === 'platform_user') {
                $message->requester_read_at = null;
            }
        });
    }

    protected $fillable = [
        'ticket_id',
        'sender_type',
        'sender_user_id',
        'sender_platform_user_id',
        'body',
        'requester_read_at',
    ];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'ticket_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    public function platformSender(): BelongsTo
    {
        return $this->belongsTo(PlatformUser::class, 'sender_platform_user_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(SupportMessageAttachment::class, 'support_message_id');
    }
}
