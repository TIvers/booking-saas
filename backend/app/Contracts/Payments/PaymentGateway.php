<?php

declare(strict_types=1);

namespace App\Contracts\Payments;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\Payout;

interface PaymentGateway
{
    /**
     * @return array{id: string, status: string, confirmation_url: ?string, deal_id: ?string}
     */
    public function createPayment(Payment $payment, Booking $booking): array;

    /**
     * @return array{id: string, status: string}
     */
    public function getPaymentStatus(Payment $payment): array;

    /**
     * @return array{id: string, status: string}
     */
    public function refund(Payment $payment, int $amountCents, string $idempotencyKey): array;

    /**
     * @return array{id: string, status: string}
     */
    public function payout(Payment $payment, Payout $payout): array;

    /**
     * @return array{id: string, status: string}
     */
    public function getPayoutStatus(Payout $payout): array;

    /**
     * @param  array{event_id: string, event_type: string, object_id: string, object_type: string}  $event
     * @return array{status: string, metadata: array<string, mixed>, payment_id: ?string, amount_cents: ?int}
     */
    public function retrieveWebhookResource(array $event): array;

    /**
     * @param  array<string, mixed>  $payload
     * @return array{event_id: string, event_type: string, object_id: string, object_type: string}
     */
    public function parseWebhook(array $payload): array;
}
