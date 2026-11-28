<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;

class SupportRealtimeConfigController
{
    public function show(): JsonResponse
    {
        $applicationUrl = (string) config('app.url');
        $scheme = parse_url($applicationUrl, PHP_URL_SCHEME) ?: 'https';
        $host = parse_url($applicationUrl, PHP_URL_HOST) ?: '';
        $publicPort = (int) (parse_url($applicationUrl, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 8080));
        $key = (string) config('broadcasting.connections.reverb.key');

        return response()->json([
            'data' => [
                'enabled' => $key !== '' && $host !== '',
                'key' => $key,
                'host' => $host,
                'port' => $publicPort,
                'force_tls' => $scheme === 'https',
            ],
        ])->header('Cache-Control', 'no-store, private');
    }
}
