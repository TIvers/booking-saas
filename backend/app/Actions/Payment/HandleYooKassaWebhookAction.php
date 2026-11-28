<?php

declare(strict_types=1);

namespace App\Actions\Payment;

use App\Actions\Booking\ScheduleTelegramReminders;
use App\Enums\BookingStatus;
use App\Enums\DisputeStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Jobs\SendTelegramNotification;
use App\Models\Booking;
use App\Models\Dispute;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Payout;
use App\Models\SupportTicket;
use App\Payments\PaymentStateMachine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class HandleYooKassaWebhookAction
{
    /**
     * @param  array{event_id: string, event_type: string, object_id: string, object_type: string}  $event
     * @param  array{status: string, metadata: array<string, mixed>, payment_id: ?string, amount_cents: ?int}  $resource
     */
    public function execute(array $event, array $resource): void
    {
        DB::transaction(function () use ($event, $resource): void {
            if (PaymentEvent::query()
                ->where('provider', 'yookassa')
                ->where('provider_event_id', $event['event_id'])
                ->exists()) {
                return;
            }

            $localPaymentId = filter_var(
                $resource['metadata']['payment_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]],
            );
            $payment = $localPaymentId === false || $localPaymentId === null
                ? null
                : Payment::query()->find($localPaymentId);

            if ($payment === null && $resource['payment_id'] !== null) {
                $payment = Payment::query()
                    ->where('provider_payment_id', $resource['payment_id'])
                    ->first();
            }

            if ($payment === null) {
                throw new \RuntimeException('The YooKassa webhook does not match a local payment.');
            }

            $payment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->getKey());

            $now = CarbonImmutable::now('UTC');
            $inserted = DB::table('payment_events')->insertOrIgnore([
                'tenant_id' => app('currentTenant')->getKey(),
                'payment_id' => $payment->getKey(),
                'provider' => 'yookassa',
                'provider_event_id' => $event['event_id'],
                'event_type' => $event['event_type'],
                'metadata' => json_encode([
                    'object_id' => $event['object_id'],
                    'object_type' => $event['object_type'],
                    'remote_status' => $resource['status'],
                ], JSON_THROW_ON_ERROR),
                'processed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inserted === 0) {
                return;
            }

            match ($event['object_type']) {
                'payment' => $this->applyPaymentStatus($payment, $resource['status']),
                'refund' => $this->applyRefundStatus($payment, $resource['status'], $resource['amount_cents']),
                'payout' => $this->applyPayoutStatus($payment, $resource, $event['object_id']),
                'deal' => null,
                default => throw new \InvalidArgumentException('Unsupported YooKassa webhook object type.'),
            };
        });
    }

    private function applyPaymentStatus(Payment $payment, string $remoteStatus): void
    {
        if ($remoteStatus === 'succeeded' && $payment->status === PaymentStatus::Pending) {
            app(PaymentStateMachine::class)->assertCanTransition($payment->status, PaymentStatus::Held);
            $payment->status = PaymentStatus::Held;
            $payment->save();

            $booking = Booking::query()->lockForUpdate()->findOrFail($payment->booking_id);

            $tenant = app('currentTenant');
            if (
                $booking->status === BookingStatus::Frozen
                || $tenant->is_frozen
                || $tenant->archived_at !== null
            ) {
                app(RefundPaymentAction::class)->execute(
                    $payment,
                    0,
                    null,
                    'tenant-freeze-refund-'.$payment->getKey(),
                );

                return;
            }

            if ($booking->status === BookingStatus::Pending) {
                $booking->status = BookingStatus::Confirmed;
                $booking->expires_at = null;
                $booking->save();
                $tenantId = (int) app('currentTenant')->getKey();
                SendTelegramNotification::dispatch((int) $booking->getKey(), $tenantId, 'booking_confirmed')
                    ->afterCommit();
                app(ScheduleTelegramReminders::class)->execute($booking);
            }

            return;
        }

        if ($remoteStatus === 'canceled' && $payment->status === PaymentStatus::Pending) {
            app(PaymentStateMachine::class)->assertCanTransition($payment->status, PaymentStatus::Failed);
            $payment->status = PaymentStatus::Failed;
            $payment->save();
            $booking = Booking::query()->lockForUpdate()->findOrFail($payment->booking_id);

            if ($booking->status === BookingStatus::Pending) {
                $booking->status = BookingStatus::Cancelled;
                $booking->cancelled_at = CarbonImmutable::now('UTC');
                $booking->expires_at = null;
                $booking->save();
                SendTelegramNotification::dispatch(
                    (int) $booking->getKey(),
                    (int) app('currentTenant')->getKey(),
                    'booking_cancelled',
                )->afterCommit();
            }
        }
    }

    private function applyRefundStatus(Payment $payment, string $remoteStatus, ?int $amountCents): void
    {
        if ($remoteStatus !== 'succeeded' || $amountCents === null || $amountCents <= 0) {
            return;
        }

        if ($amountCents > $payment->refund_pending_cents) {
            throw new \RuntimeException('The YooKassa refund exceeds the locally reserved refund amount.');
        }

        $payment->refunded_cents += $amountCents;
        $payment->refund_pending_cents -= $amountCents;

        if ($payment->refunded_cents >= $payment->amount_cents) {
            app(PaymentStateMachine::class)->assertCanTransition($payment->status, PaymentStatus::Refunded);
            $payment->status = PaymentStatus::Refunded;
            $openDisputeIds = Dispute::query()
                ->where('payment_id', $payment->getKey())
                ->where('status', DisputeStatus::Open->value)
                ->pluck('id');
            Dispute::query()
                ->whereIn('id', $openDisputeIds)
                ->update([
                    'status' => DisputeStatus::Resolved->value,
                    'decision' => 'refund',
                    'decided_by_platform_user_id' => app()->bound('currentTenant')
                        ? app('currentTenant')->frozen_by_platform_user_id
                        : null,
                    'decided_at' => CarbonImmutable::now('UTC'),
                    'updated_at' => CarbonImmutable::now('UTC'),
                ]);
            if ($openDisputeIds->isNotEmpty()) {
                SupportTicket::query()
                    ->whereIn('linked_dispute_id', $openDisputeIds)
                    ->whereIn('status', ['open', 'assigned'])
                    ->update([
                        'status' => 'resolved',
                        'resolution' => 'Предоплата возвращена клиенту.',
                        'resolved_by_platform_user_id' => app()->bound('currentTenant')
                            ? app('currentTenant')->frozen_by_platform_user_id
                            : null,
                        'resolved_at' => CarbonImmutable::now('UTC'),
                        'updated_at' => CarbonImmutable::now('UTC'),
                    ]);
            }
        }

        $payment->save();
    }

    /**
     * @param  array{status: string, metadata: array<string, mixed>, payment_id: ?string, amount_cents: ?int}  $resource
     */
    private function applyPayoutStatus(Payment $payment, array $resource, string $externalPayoutId): void
    {
        $payoutId = filter_var(
            $resource['metadata']['payout_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );
        $payout = $payoutId === false || $payoutId === null
            ? $payment->payouts()->lockForUpdate()->first()
            : Payout::query()->lockForUpdate()->find($payoutId);

        if ($payout === null) {
            throw new \RuntimeException('The YooKassa payout webhook does not match a local payout.');
        }

        $payout->provider_payout_id = $externalPayoutId;

        if ($resource['status'] === 'succeeded') {
            $payout->status = PayoutStatus::Succeeded;
            $payout->next_retry_at = null;
            $payout->last_error = null;
            $payout->save();

            if ($payment->status === PaymentStatus::Released) {
                app(PaymentStateMachine::class)->assertCanTransition($payment->status, PaymentStatus::PaidOut);
                $payment->status = PaymentStatus::PaidOut;
                $payment->save();
            }

            return;
        }

        if (in_array($resource['status'], ['canceled', 'failed'], true)) {
            $payout->status = PayoutStatus::Failed;
            $payout->retry_count++;
            $payout->next_retry_at = CarbonImmutable::now('UTC')->addMinutes(
                min(1440, 5 * (2 ** min(8, $payout->retry_count - 1))),
            );
            $payout->last_error = 'YooKassa reported payout status: '.$resource['status'];
            $payout->save();
        }
    }
}
