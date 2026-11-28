<?php

use App\Enums\PaymentStatus;
use App\Payments\PaymentStateMachine;

it('allows only supported payment state transitions', function (
    PaymentStatus $from,
    PaymentStatus $to,
): void {
    (new PaymentStateMachine)->assertCanTransition($from, $to);
    expect(true)->toBeTrue();
})->with([
    'payment success enters hold' => [PaymentStatus::Pending, PaymentStatus::Held],
    'hold may be disputed' => [PaymentStatus::Held, PaymentStatus::Disputed],
    'hold may be refunded' => [PaymentStatus::Held, PaymentStatus::Refunded],
    'hold may be released' => [PaymentStatus::Held, PaymentStatus::Released],
    'dispute may be refunded' => [PaymentStatus::Disputed, PaymentStatus::Refunded],
    'dispute may be released by decision' => [PaymentStatus::Disputed, PaymentStatus::Released],
    'release may complete payout' => [PaymentStatus::Released, PaymentStatus::PaidOut],
]);

it('rejects invalid payment transitions', function (
    PaymentStatus $from,
    PaymentStatus $to,
): void {
    (new PaymentStateMachine)->assertCanTransition($from, $to);
})->with([
    'pending cannot be refunded directly' => [PaymentStatus::Pending, PaymentStatus::Refunded],
    'disputed cannot be paid out directly' => [PaymentStatus::Disputed, PaymentStatus::PaidOut],
    'paid out cannot be refunded' => [PaymentStatus::PaidOut, PaymentStatus::Refunded],
])->throws(DomainException::class);
