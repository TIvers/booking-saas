<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;

class PlatformErrorCodeController
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => config('api_errors.codes', [])]);
    }
}
