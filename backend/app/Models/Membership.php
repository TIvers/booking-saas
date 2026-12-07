<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Role;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Membership extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'user_id',
        'role',
        'username',
        'browser_toasts_enabled',
        'telegram_notifications_enabled',
    ];

    protected function casts(): array
    {
        return [
            'role' => Role::class,
            'browser_toasts_enabled' => 'boolean',
            'telegram_notifications_enabled' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
