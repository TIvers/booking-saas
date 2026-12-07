<?php

declare(strict_types=1);

namespace App\Actions\Booking;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Jobs\SendTelegramNotification;
use App\Models\Booking;
use App\Models\BookingChange;
use App\Models\Payment;
use App\Services\UserNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class CancelBookingAction
{
    /**
     * @return array{booking: Booking, retained_deposit_cents: int, refund_due_cents: int}
     */
    public function execute(
        Booking $booking,
        bool $customerInitiated,
        ?int $actorUserId = null,
        ?string $reason = null,
    ): array {
        return DB::transaction(function () use ($booking, $customerInitiated, $actorUserId, $reason): array {
            $booking = Booking::query()
                ->with(['service', 'resource'])
                ->lockForUpdate()
                ->findOrFail($booking->getKey());

            if (! in_array($booking->status, [BookingStatus::Pending, BookingStatus::Confirmed], true)) {
                abort(409, 'This booking can no longer be cancelled.');
            }

            $now = CarbonImmutable::now('UTC');

            if ($booking->starts_at->lessThanOrEqualTo($now)) {
                abort(409, 'A booking that has already started cannot be cancelled.');
            }

            $paidAmount = (int) $booking->payment()
                ->where('status', PaymentStatus::Succeeded->value)
                ->where('provider', '!=', 'demo')
                ->sum('amount_cents');

            $isLateCustomerCancellation = $customerInitiated
                && $booking->status === BookingStatus::Confirmed
                && $booking->starts_at->lessThan(
                    $now->addHours((int) config('booking.free_cancellation_hours')),
                );

            $retainedDeposit = $isLateCustomerCancellation
                ? min(
                    (int) ($booking->deposit_cents ?? $booking->service?->deposit_cents ?? $booking->resource?->deposit_cents ?? 0),
                    $paidAmount,
                )
                : 0;

            $booking->status = BookingStatus::Cancelled;
            $booking->cancelled_at = $now;
            $booking->expires_at = null;
            $booking->save();
            BookingChange::query()->create([
                'booking_id' => $booking->getKey(),
                'actor_user_id' => $actorUserId,
                'action' => 'cancelled',
                'from_starts_at' => $booking->starts_at,
                'to_starts_at' => null,
                'reason' => $reason,
            ]);
            Payment::query()
                ->where('booking_id', $booking->getKey())
                ->where('provider', 'demo')
                ->where('status', PaymentStatus::Pending->value)
                ->update(['status' => PaymentStatus::Failed->value, 'updated_at' => $now]);
            SendTelegramNotification::dispatch(
                (int) $booking->getKey(),
                (int) app('currentTenant')->getKey(),
                'booking_cancelled',
            )->afterCommit();
            if ($customerInitiated) {
                app(UserNotificationService::class)->customerCancelledBooking($booking, $reason);
            }

            return [
                'booking' => $booking,
                'retained_deposit_cents' => $retainedDeposit,
                'refund_due_cents' => $paidAmount - $retainedDeposit,
            ];
        });
    }
}
