<?php

declare(strict_types=1);

namespace App\Payments;

use App\Enums\PaymentStatus;
use DomainException;

class PaymentStateMachine
{
    /**
     * @var array<string, list<PaymentStatus>>
     */
    private const TRANSITIONS = [
        'pending' => [PaymentStatus::Held, PaymentStatus::Failed],
        'held' => [PaymentStatus::Disputed, PaymentStatus::Refunded, PaymentStatus::Released],
        'disputed' => [PaymentStatus::Refunded, PaymentStatus::Released],
        'released' => [PaymentStatus::PaidOut, PaymentStatus::Refunded],
        'succeeded' => [PaymentStatus::Refunded],
        'failed' => [],
        'paid_out' => [],
        'refunded' => [],
    ];

    public function assertCanTransition(PaymentStatus $from, PaymentStatus $to): void
    {
        if (! in_array($to, self::TRANSITIONS[$from->value] ?? [], true)) {
            throw new DomainException("Payment transition {$from->value} -> {$to->value} is not allowed.");
        }
    }
}
