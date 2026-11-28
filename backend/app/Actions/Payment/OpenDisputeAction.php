<?php

declare(strict_types=1);

namespace App\Actions\Payment;

use App\Enums\DisputeStatus;
use App\Enums\PaymentStatus;
use App\Models\Dispute;
use App\Models\Payment;
use App\Models\PaymentEvent;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

class OpenDisputeAction
{
    public function execute(Payment $payment, int $customerId, string $reason): Dispute
    {
        return DB::transaction(function () use ($payment, $customerId, $reason): Dispute {
            $payment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->getKey());

            if ((int) $payment->booking->customer_id !== $customerId) {
                abort(403);
            }

            if ($payment->status !== PaymentStatus::Held) {
                throw new DomainException('A dispute can only be opened while the payment is held.');
            }

            if ($payment->hold_until === null || $payment->hold_until->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
                throw new DomainException('The dispute window has closed.');
            }

            if ($payment->disputes()->where('status', DisputeStatus::Open->value)->exists()) {
                throw new DomainException('An open dispute already exists for this payment.');
            }

            $dispute = Dispute::query()->create([
                'payment_id' => $payment->getKey(),
                'opened_by' => $customerId,
                'reason' => $reason,
                'status' => DisputeStatus::Open,
            ]);

            app(TransitionPaymentAction::class)->execute(
                $payment,
                PaymentStatus::Disputed,
                'dispute.opened',
                $customerId,
                ['dispute_id' => (int) $dispute->getKey()],
            );

            PaymentEvent::query()->create([
                'payment_id' => $payment->getKey(),
                'provider' => $payment->provider,
                'event_type' => 'dispute.opened',
                'actor_user_id' => $customerId,
                'metadata' => ['dispute_id' => (int) $dispute->getKey()],
                'processed_at' => CarbonImmutable::now('UTC'),
            ]);

            return $dispute;
        });
    }
}
