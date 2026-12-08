<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Resource extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'location_id',
        'name',
        'description',
        'hourly_rate_cents',
        'deposit_cents',
        'capacity',
        'layout_column',
        'layout_row',
        'table_shape',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'hourly_rate_cents' => 'integer',
            'deposit_cents' => 'integer',
            'capacity' => 'integer',
            'layout_column' => 'integer',
            'layout_row' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }
}
