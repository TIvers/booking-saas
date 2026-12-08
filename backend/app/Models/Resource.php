<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $location_id
 * @property string $name
 * @property int $hourly_rate_cents
 * @property int $deposit_cents
 * @property int|null $capacity
 * @property int|null $layout_column
 * @property int|null $layout_row
 * @property string|null $table_shape
 * @property string|null $photo_path
 * @property bool $is_active
 */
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

    protected $hidden = ['photo_path'];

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
