<?php

declare(strict_types=1);

return [
    'driver' => env('PAYMENTS_DRIVER', 'demo'),
    'demo_enabled' => env('PAYMENTS_DEMO_ENABLED', false),
    'platform_commission_bps' => (int) env('PAYMENTS_PLATFORM_COMMISSION_BPS', 500),
    'hold_hours' => (int) env('PAYMENTS_HOLD_HOURS', 24),
    'dispute_window_hours' => (int) env('PAYMENTS_DISPUTE_WINDOW_HOURS', 24),
    'free_cancellation_hours' => (int) env('PAYMENTS_FREE_CANCELLATION_HOURS', 24),
    'allow_partial_refunds' => env('PAYMENTS_ALLOW_PARTIAL_REFUNDS', true),
    'platform_admin_emails' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('PAYMENTS_PLATFORM_ADMIN_EMAILS', '')),
    ))),
    'return_url' => env('PAYMENTS_RETURN_URL'),
    'yookassa_webhook_ips' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env(
            'PAYMENTS_YOOKASSA_WEBHOOK_IPS',
            '185.71.76.0/27,185.71.77.0/27,77.75.153.0/25,77.75.156.11,77.75.156.35,77.75.154.128/25,2a02:5180::/32',
        )),
    ))),
    'yookassa' => [
        'shop_id' => env('YOOKASSA_SHOP_ID'),
        'secret_key' => env('YOOKASSA_SECRET_KEY'),
    ],
];
