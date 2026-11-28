<?php

declare(strict_types=1);

namespace App\Payments;

use App\Contracts\Payments\PaymentGateway;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Payout;
use Illuminate\Support\Str;
use InvalidArgumentException;

class DemoPaymentGateway implements PaymentGateway
{
    public function createPayment(Payment $payment, Booking $booking): array
    {
        return [
            'id' => $payment->provider_payment_id ?? 'demo-'.Str::uuid(),
            'status' => 'pending',
            'confirmation_url' => null,
            'deal_id' => null,
        ];
    }

    public function getPaymentStatus(Payment $payment): array
    {
        return [
            'id' => $payment->provider_payment_id ?? (string) $payment->getKey(),
            'status' => $payment->status->value,
        ];
    }

    public function refund(Payment $payment, int $amountCents, string $idempotencyKey): array
    {
        return [
            'id' => 'demo-refund-'.$idempotencyKey,
            'status' => 'succeeded',
        ];
    }

    public function payout(Payment $payment, Payout $payout): array
    {
        return [
            'id' => $payout->provider_payout_id ?? 'demo-payout-'.Str::uuid(),
            'status' => 'succeeded',
        ];
    }

    public function retrieveWebhookResource(array $event): array
    {
        return [
            'status' => 'succeeded',
            'metadata' => [],
            'payment_id' => null,
            'amount_cents' => null,
        ];
    }

    public function getPayoutStatus(Payout $payout): array
    {
        return [
            'id' => $payout->provider_payout_id ?? 'demo-payout-'.$payout->getKey(),
            'status' => $payout->status->value,
        ];
    }

    public function parseWebhook(array $payload): array
    {
        $eventType = $payload['event'] ?? null;
        $objectId = data_get($payload, 'object.id');

        if (! is_string($eventType) || ! is_string($objectId)) {
            throw new InvalidArgumentException('The demo webhook payload is incomplete.');
        }

        return [
            'event_id' => $eventType.':'.$objectId,
            'event_type' => $eventType,
            'object_id' => $objectId,
            'object_type' => strstr($eventType, '.', true) ?: '',
        ];
    }
}
