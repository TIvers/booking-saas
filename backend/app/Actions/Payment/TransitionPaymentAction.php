<?php

declare(strict_types=1);

namespace App\Actions\Payment;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Payments\PaymentStateMachine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class TransitionPaymentAction
{
    /**
     * @param  array<string, scalar|null>  $metadata
     */
    public function execute(
        Payment $payment,
        PaymentStatus $to,
        string $eventType,
        ?int $actorUserId = null,
        array $metadata = [],
    ): Payment {
        return DB::transaction(function () use ($payment, $to, $eventType, $actorUserId, $metadata): Payment {
            $lockedPayment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->getKey());

            if ($lockedPayment->status === $to) {
                return $lockedPayment;
            }

            app(PaymentStateMachine::class)->assertCanTransition($lockedPayment->status, $to);

            if (
                $to === PaymentStatus::Released
                && $lockedPayment->disputes()->where('status', 'open')->exists()
            ) {
                throw new \DomainException('A payment with an open dispute cannot be released.');
            }

            $lockedPayment->status = $to;

            if ($to === PaymentStatus::Released) {
                $lockedPayment->released_at = CarbonImmutable::now('UTC');
            }

            $lockedPayment->save();
            PaymentEvent::query()->create([
                'payment_id' => $lockedPayment->getKey(),
                'provider' => $lockedPayment->provider,
                'event_type' => $eventType,
                'actor_user_id' => $actorUserId,
                'metadata' => $metadata,
                'processed_at' => CarbonImmutable::now('UTC'),
            ]);

            return $lockedPayment;
        });
    }
}
