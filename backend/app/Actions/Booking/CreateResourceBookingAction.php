<?php

declare(strict_types=1);

namespace App\Actions\Booking;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\SlotAlreadyTakenException;
use App\Jobs\ReleaseExpiredReservations;
use App\Jobs\SendTelegramNotification;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Resource;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Slots\ResourceSlotGenerator;
use App\Services\Slots\Slot;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class CreateResourceBookingAction
{
    public function __construct(
        private readonly ResourceSlotGenerator $slotGenerator,
        private readonly ScheduleTelegramReminders $reminders,
    ) {}

    public function execute(
        User $customer,
        Resource $resource,
        CarbonImmutable $startsAt,
        int $durationMinutes,
        ?int $guestCount = null,
    ): Booking {
        try {
            return DB::transaction(function () use ($customer, $resource, $startsAt, $durationMinutes, $guestCount): Booking {
                $now = CarbonImmutable::now('UTC');
                $tenant = Tenant::query()->lockForUpdate()->findOrFail(app('currentTenant')->getKey());

                if ($tenant->is_frozen || $tenant->archived_at !== null) {
                    abort(409, 'This organization is not accepting new bookings.');
                }
                if ($guestCount !== null) {
                    $durationMinutes = $tenant->restaurantSeatingDurationMinutes();
                }

                $resource = Resource::query()
                    ->with('location')
                    ->lockForUpdate()
                    ->findOrFail($resource->getKey());
                if (! $resource->is_active || ! $resource->location->is_active) {
                    abort(409, 'This resource is not accepting new bookings.');
                }
                if ($guestCount !== null && ($resource->capacity === null || $resource->capacity < $guestCount)) {
                    abort(409, 'This table cannot accommodate the selected number of guests.');
                }

                $this->cancelExpiredReservations($resource, $now);
                $localDate = $startsAt->setTimezone($resource->location->timezone)->startOfDay();
                $slot = $this->findSlot(
                    $resource,
                    $localDate,
                    $startsAt,
                    $durationMinutes,
                    $now,
                );

                if ($slot === null) {
                    throw new SlotAlreadyTakenException;
                }

                $priceCents = $guestCount === null
                    ? $this->priceCents((int) $resource->hourly_rate_cents, $durationMinutes)
                    : 0;
                $depositCents = $guestCount === null ? (int) $resource->deposit_cents : 0;
                $requiresDeposit = $depositCents > 0;
                $expiresAt = $requiresDeposit
                    ? $now->addMinutes((int) config('booking.reservation_ttl_minutes'))
                    : null;

                $booking = Booking::query()->create([
                    'resource_id' => $resource->getKey(),
                    'customer_id' => $customer->getAuthIdentifier(),
                    'starts_at' => $slot->startsAt,
                    'ends_at' => $slot->endsAt,
                    'price_cents' => $priceCents,
                    'deposit_cents' => $depositCents,
                    'guest_count' => $guestCount,
                    'status' => $requiresDeposit ? BookingStatus::Pending : BookingStatus::Confirmed,
                    'expires_at' => $expiresAt,
                ]);

                $tenantId = (int) app('currentTenant')->getKey();
                SendTelegramNotification::dispatch(
                    (int) $booking->getKey(),
                    $tenantId,
                    'booking_created',
                )->afterCommit();

                if (! $requiresDeposit) {
                    $this->reminders->execute($booking);
                }

                if ($expiresAt !== null) {
                    ReleaseExpiredReservations::dispatch(
                        (int) $booking->getKey(),
                        $tenantId,
                    )->delay($expiresAt)->afterCommit();
                }

                return $booking;
            });
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? (string) $exception->getCode()) !== '23P01') {
                throw $exception;
            }

            throw new SlotAlreadyTakenException(previous: $exception);
        }
    }

    private function findSlot(
        Resource $resource,
        CarbonImmutable $localDate,
        CarbonImmutable $startsAt,
        int $durationMinutes,
        CarbonImmutable $now,
    ): ?Slot {
        foreach ($this->slotGenerator->forDay($resource, $localDate, $durationMinutes, $now) as $slot) {
            if ($slot->startsAt->utc()->equalTo($startsAt->utc())) {
                return $slot;
            }
        }

        return null;
    }

    private function priceCents(int $hourlyRateCents, int $durationMinutes): int
    {
        $centsPerMinute = intdiv($hourlyRateCents, 60);
        $remainingCentsPerMinute = $hourlyRateCents % 60;

        return $centsPerMinute * $durationMinutes
            + intdiv($remainingCentsPerMinute * $durationMinutes + 30, 60);
    }

    private function cancelExpiredReservations(Resource $resource, CarbonImmutable $now): void
    {
        $expiredBookings = Booking::query()
            ->where('resource_id', $resource->getKey())
            ->where('status', BookingStatus::Pending->value)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now);
        $expiredBookingIds = (clone $expiredBookings)->pluck('id');

        if ($expiredBookingIds->isEmpty()) {
            return;
        }

        Payment::query()
            ->whereIn('booking_id', $expiredBookingIds)
            ->where('provider', 'demo')
            ->where('status', PaymentStatus::Pending->value)
            ->update([
                'status' => PaymentStatus::Failed->value,
                'updated_at' => $now,
            ]);

        $expiredBookings->update([
            'status' => BookingStatus::Cancelled->value,
            'cancelled_at' => $now,
            'expires_at' => null,
            'updated_at' => $now,
        ]);

        foreach ($expiredBookingIds as $bookingId) {
            SendTelegramNotification::dispatch(
                (int) $bookingId,
                (int) app('currentTenant')->getKey(),
                'booking_cancelled',
            )->afterCommit();
        }
    }
}
