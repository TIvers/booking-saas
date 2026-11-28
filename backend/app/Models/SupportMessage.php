<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupportMessage extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'ticket_id',
        'sender_type',
        'sender_user_id',
        'sender_platform_user_id',
        'body',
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
}
