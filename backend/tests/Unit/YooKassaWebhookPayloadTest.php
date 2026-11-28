<?php

use App\Payments\DemoPaymentGateway;

it('parses a demo webhook with an object identifier', function (): void {
    $event = (new DemoPaymentGateway)->parseWebhook([
        'event' => 'payment.succeeded',
        'object' => ['id' => '2855940e-000f-5000-9000-1ef78d597562'],
    ]);

    expect($event)
        ->event_id->toBe('payment.succeeded:2855940e-000f-5000-9000-1ef78d597562')
        ->event_type->toBe('payment.succeeded')
        ->object_type->toBe('payment');
});

it('rejects an incomplete webhook payload', function (): void {
    (new DemoPaymentGateway)->parseWebhook(['event' => 'payment.succeeded']);
})->throws(InvalidArgumentException::class);
