<?php

declare(strict_types=1);

namespace App\Actions\Payment;

use App\Contracts\Payments\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentEvent;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RefundPaymentAction
{
    public function execute(
        Payment $payment,
        int $amountCents,
        ?int $actorUserId = null,
        ?string $idempotencyKey = null,
    ): Payment {
        return DB::transaction(function () use ($payment, $amountCents, $actorUserId, $idempotencyKey): Payment {
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->getKey());

            $availableCents = $payment->amount_cents - $payment->refunded_cents - $payment->refund_pending_cents;
            $refundCents = $amountCents === 0 ? $availableCents : $amountCents;

            if (! config('payments.allow_partial_refunds') && $refundCents !== $payment->amount_cents) {
                throw new DomainException('Partial refunds are disabled.');
            }

            if ($refundCents <= 0 || $refundCents > $availableCents) {
                throw new DomainException('The refund amount is outside the available payment balance.');
            }

            if (in_array($payment->status, [PaymentStatus::PaidOut, PaymentStatus::Refunded, PaymentStatus::Failed], true)) {
                throw new DomainException('This payment cannot be refunded in its current state.');
            }

            $payment->refund_pending_cents += $refundCents;
            $payment->save();

            $key = $idempotencyKey
                ?? 'refund-'.$payment->getKey().'-'.$payment->refund_pending_cents.'-'.Str::orderedUuid();
            $response = app(PaymentGateway::class)->refund($payment, $refundCents, $key);

            PaymentEvent::query()->create([
                'payment_id' => $payment->getKey(),
                'provider' => $payment->provider,
                'provider_event_id' => $response['id'],
                'event_type' => 'refund.requested',
                'actor_user_id' => $actorUserId,
                'metadata' => [
                    'amount_cents' => $refundCents,
                    'remote_status' => $response['status'],
                ],
                'processed_at' => CarbonImmutable::now('UTC'),
            ]);

            return $payment->fresh();
        });
    }
}
