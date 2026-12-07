<?php

declare(strict_types=1);

namespace App\Actions\Payment;

use App\Contracts\Payments\PaymentGateway;
use App\Enums\BookingStatus;
use App\Enums\PaymentAccountStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class CreateBookingPaymentAction
{
    /**
     * @return array{payment: Payment, confirmation_url: ?string}
     */
    public function execute(Booking $booking, int $customerId): array
    {
        if (config('payments.driver') !== 'yookassa') {
            abort(404);
        }

        $payment = DB::transaction(function () use ($booking, $customerId): Payment {
            $booking = Booking::query()
                ->with(['service', 'resource'])
                ->lockForUpdate()
                ->findOrFail($booking->getKey());

            if ((int) $booking->customer_id !== $customerId) {
                abort(403);
            }

            if ($booking->status !== BookingStatus::Pending) {
                abort(409, 'Only a pending booking can be paid.');
            }

            if ($booking->expires_at === null || $booking->expires_at->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
                abort(410, 'The booking reservation has expired.');
            }

            $amountCents = (int) (
                $booking->deposit_cents
                ?? $booking->service?->deposit_cents
                ?? $booking->resource?->deposit_cents
                ?? 0
            );

            if ($amountCents <= 0) {
                abort(422, 'This booking does not require a deposit.');
            }

            $account = PaymentAccount::query()
                ->where('status', PaymentAccountStatus::Active->value)
                ->first();

            if ($account === null || $account->payout_token === null || $account->payout_token === '') {
                abort(409, 'The organization has not completed payment account setup.');
            }

            $existingPayment = Payment::query()
                ->where('booking_id', $booking->getKey())
                ->where('provider', 'yookassa')
                ->lockForUpdate()
                ->first();

            if ($existingPayment !== null) {
                if ($existingPayment->status === PaymentStatus::Pending) {
                    return $existingPayment->load('paymentAccount');
                }

                abort(409, 'A payment has already been completed for this booking.');
            }

            $basisPoints = (int) config('payments.platform_commission_bps');
            $platformFeeCents = intdiv($amountCents * $basisPoints, 10000);

            if ($basisPoints < 1 || $basisPoints >= 10000 || $platformFeeCents <= 0 || $platformFeeCents >= $amountCents) {
                throw new LogicException('The configured platform commission is outside the supported range.');
            }

            $holdHours = max(
                (int) config('payments.hold_hours'),
                (int) config('payments.dispute_window_hours'),
            );
            $payment = Payment::query()->create([
                'booking_id' => $booking->getKey(),
                'payment_account_id' => $account->getKey(),
                'provider' => 'yookassa',
                'idempotency_key' => (string) Str::uuid(),
                'status' => PaymentStatus::Pending,
                'amount_cents' => $amountCents,
                'platform_fee_cents' => $platformFeeCents,
                'refunded_cents' => 0,
                'currency' => app('currentTenant')->currency,
                'hold_until' => $booking->ends_at->addHours($holdHours),
            ]);

            PaymentEvent::query()->create([
                'payment_id' => $payment->getKey(),
                'provider' => 'yookassa',
                'event_type' => 'payment.created',
                'actor_user_id' => $customerId,
                'metadata' => [
                    'amount_cents' => $amountCents,
                    'currency' => $payment->currency,
                ],
                'processed_at' => CarbonImmutable::now('UTC'),
            ]);

            return $payment->load('paymentAccount');
        });

        $gatewayResponse = app(PaymentGateway::class)
            ->createPayment($payment, $payment->booking()->with(['service', 'resource'])->firstOrFail());

        $payment = DB::transaction(function () use ($payment, $gatewayResponse): Payment {
            $lockedPayment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->getKey());
            $lockedPayment->provider_payment_id = $gatewayResponse['id'];
            $lockedPayment->deal_id = $gatewayResponse['deal_id'];
            $lockedPayment->save();

            return $lockedPayment;
        });

        return [
            'payment' => $payment,
            'confirmation_url' => $gatewayResponse['confirmation_url'],
        ];
    }
}
