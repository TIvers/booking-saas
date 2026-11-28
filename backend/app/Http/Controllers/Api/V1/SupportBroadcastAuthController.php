<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;

class SupportBroadcastAuthController
{
    public function __invoke(Request $request): mixed
    {
        return Broadcast::auth($request);
    }
}
