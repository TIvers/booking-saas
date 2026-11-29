<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformReview extends Model
{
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
