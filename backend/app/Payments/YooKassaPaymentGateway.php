<?php

declare(strict_types=1);

namespace App\Payments;

use App\Contracts\Payments\PaymentGateway;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Payout;
use InvalidArgumentException;
use LogicException;
use YooKassa\Client;

class YooKassaPaymentGateway implements PaymentGateway
{
    private Client $client;

    public function __construct(?Client $client = null)
    {
        $shopId = config('payments.yookassa.shop_id');
        $secretKey = config('payments.yookassa.secret_key');

        if ($client === null && (! is_string($shopId) || $shopId === '' || ! is_string($secretKey) || $secretKey === '')) {
            throw new LogicException('YooKassa credentials are not configured.');
        }

        $this->client = $client ?? new Client;

        if ($client === null) {
            $this->client->setAuth($shopId, $secretKey);
        }
    }

    public function createPayment(Payment $payment, Booking $booking): array
    {
        $account = $payment->paymentAccount;

        if ($account === null || $account->status->value !== 'active') {
            throw new LogicException('The organization payment account is not active.');
        }

        if ($account->payout_token === null || $account->payout_token === '') {
            throw new LogicException('The organization payout token is not configured.');
        }

        $dealId = $payment->deal_id;

        if ($dealId === null) {
            $deal = $this->client->createDeal([
                'type' => 'safe_deal',
                'fee_moment' => 'payment_succeeded',
                'metadata' => [
                    'booking_id' => (string) $booking->getKey(),
                    'payment_id' => (string) $payment->getKey(),
                    'tenant_id' => (string) $payment->tenant_id,
                ],
            ], $payment->idempotency_key.'-deal');
            $dealId = $deal->getId();
        }

        $payoutCents = $payment->amount_cents - $payment->platform_fee_cents;
        $response = $this->client->createPayment([
            'amount' => [
                'value' => $this->formatAmount($payment->amount_cents),
                'currency' => $payment->currency,
            ],
            'capture' => true,
            'confirmation' => [
                'type' => 'redirect',
                'return_url' => config('payments.return_url') ?: config('app.url'),
            ],
            'description' => 'Booking #'.$booking->getKey(),
            'deal' => [
                'id' => $dealId,
                'settlements' => [[
                    'type' => 'payout',
                    'amount' => [
                        'value' => $this->formatAmount($payoutCents),
                        'currency' => $payment->currency,
                    ],
                ]],
            ],
            'metadata' => [
                'booking_id' => (string) $booking->getKey(),
                'payment_id' => (string) $payment->getKey(),
                'tenant_id' => (string) $payment->tenant_id,
            ],
        ], $payment->idempotency_key);

        return [
            'id' => $response->getId(),
            'status' => $response->getStatus(),
            'confirmation_url' => $response->getConfirmation()?->getConfirmationUrl(),
            'deal_id' => $dealId,
        ];
    }

    public function getPaymentStatus(Payment $payment): array
    {
        if ($payment->provider_payment_id === null) {
            throw new LogicException('The payment has no YooKassa payment ID.');
        }

        $response = $this->client->getPaymentInfo($payment->provider_payment_id);

        return [
            'id' => $response->getId(),
            'status' => $response->getStatus(),
        ];
    }

    public function refund(Payment $payment, int $amountCents, string $idempotencyKey): array
    {
        if ($payment->provider_payment_id === null || $payment->deal_id === null) {
            throw new LogicException('The payment is missing its YooKassa payment or deal ID.');
        }

        if ($amountCents <= 0 || $amountCents > $payment->amount_cents) {
            throw new InvalidArgumentException('The refund amount is outside the payment balance.');
        }

        $amount = [
            'value' => $this->formatAmount($amountCents),
            'currency' => $payment->currency,
        ];
        $response = $this->client->createRefund([
            'amount' => $amount,
            'deal' => [
                'refund_settlements' => [[
                    'type' => 'payout',
                    'amount' => $amount,
                ]],
            ],
            'payment_id' => $payment->provider_payment_id,
            'description' => 'Booking refund #'.$payment->booking_id,
            'metadata' => [
                'payment_id' => (string) $payment->getKey(),
                'tenant_id' => (string) $payment->tenant_id,
                'refund_amount_cents' => (string) $amountCents,
            ],
        ], $idempotencyKey);

        return [
            'id' => $response->getId(),
            'status' => $response->getStatus(),
        ];
    }

    public function payout(Payment $payment, Payout $payout): array
    {
        if ($payment->deal_id === null) {
            throw new LogicException('The payment has no YooKassa deal ID.');
        }

        $account = $payout->paymentAccount;

        if ($account === null || $account->status->value !== 'active' || ! $account->payout_token) {
            throw new LogicException('An active organization payout account is required.');
        }

        $response = $this->client->createPayout([
            'amount' => [
                'value' => $this->formatAmount($payout->amount_cents),
                'currency' => $payment->currency,
            ],
            'payout_token' => $account->payout_token,
            'description' => 'Booking payout #'.$payment->booking_id,
            'metadata' => [
                'payment_id' => (string) $payment->getKey(),
                'payout_id' => (string) $payout->getKey(),
                'tenant_id' => (string) $payment->tenant_id,
            ],
            'deal' => [
                'id' => $payment->deal_id,
            ],
        ], $payout->idempotency_key);

        return [
            'id' => $response->getId(),
            'status' => $response->getStatus(),
        ];
    }

    public function getPayoutStatus(Payout $payout): array
    {
        if ($payout->provider_payout_id === null) {
            throw new LogicException('The payout has no YooKassa payout ID.');
        }

        $response = $this->client->getPayoutInfo($payout->provider_payout_id);

        return [
            'id' => $response->getId(),
            'status' => $response->getStatus(),
        ];
    }

    public function retrieveWebhookResource(array $event): array
    {
        $resource = match ($event['object_type']) {
            'payment' => $this->client->getPaymentInfo($event['object_id']),
            'deal' => $this->client->getDealInfo($event['object_id']),
            'refund' => $this->client->getRefundInfo($event['object_id']),
            'payout' => $this->client->getPayoutInfo($event['object_id']),
            default => throw new InvalidArgumentException('Unsupported YooKassa webhook object type.'),
        };

        $paymentId = null;
        $metadata = [];
        $amountCents = null;

        if ($event['object_type'] === 'refund') {
            $paymentId = $resource->getPaymentId();
            $parentPayment = $paymentId === null ? null : $this->client->getPaymentInfo($paymentId);
            $metadata = $this->metadataValues($parentPayment?->getMetadata());
            $amountCents = $this->amountToCents($resource->getAmount()?->getValue());
        } else {
            $metadata = $this->metadataValues($resource->getMetadata());

            if ($event['object_type'] === 'payment') {
                $paymentId = $resource->getId();
            }
        }

        return [
            'status' => (string) $resource->getStatus(),
            'metadata' => $metadata,
            'payment_id' => $paymentId,
            'amount_cents' => $amountCents,
        ];
    }

    public function parseWebhook(array $payload): array
    {
        $eventType = $payload['event'] ?? null;
        $objectId = data_get($payload, 'object.id');

        if (! is_string($eventType) || ! is_string($objectId)) {
            throw new InvalidArgumentException('The YooKassa webhook payload is incomplete.');
        }

        return [
            'event_id' => $eventType.':'.$objectId,
            'event_type' => $eventType,
            'object_id' => $objectId,
            'object_type' => strstr($eventType, '.', true) ?: '',
        ];
    }

    private function formatAmount(int $amountCents): string
    {
        if ($amountCents < 0) {
            throw new InvalidArgumentException('Payment amounts cannot be negative.');
        }

        return intdiv($amountCents, 100).'.'.str_pad((string) ($amountCents % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * @return array<string, mixed>
     */
    private function metadataValues(mixed $metadata): array
    {
        if ($metadata === null) {
            return [];
        }

        if (method_exists($metadata, 'toArray')) {
            return $metadata->toArray();
        }

        return (array) $metadata;
    }

    private function amountToCents(?string $amount): ?int
    {
        if ($amount === null || preg_match('/^(0|[1-9][0-9]*)\\.([0-9]{2})$/D', $amount, $matches) !== 1) {
            return null;
        }

        return ((int) $matches[1] * 100) + (int) $matches[2];
    }
}
