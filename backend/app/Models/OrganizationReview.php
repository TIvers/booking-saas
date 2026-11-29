<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class OrganizationReview extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'user_id',
        'author_name',
        'rating',
        'body',
        'images',
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'images' => 'array',
        ];
    }
}
