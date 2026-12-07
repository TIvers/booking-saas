<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\Role;
use App\Jobs\SendTenantTelegramMessage;
use App\Models\Booking;
use App\Models\Location;
use App\Models\Membership;
use App\Models\SupportTicket;
use App\Models\UserNotification;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;

class UserNotificationService
{
    public function bookingCreated(Booking $booking): void
    {
        $booking->loadMissing(['customer', 'service', 'staff.location', 'resource.location']);
        $message = $booking->resource !== null
            ? \sprintf(
                'Новое бронирование №%d: клиент %s, %s.',
                $booking->getKey(),
                $booking->customer?->name ?? 'клиент',
                $this->bookingSummary($booking),
            )
            : \sprintf(
                'Новая запись №%d: клиент %s, %s, %s — %s.',
                $booking->getKey(),
                $booking->customer?->name ?? 'клиент',
                $booking->service->name,
                $booking->staff->display_name,
                $this->formatDate($booking->starts_at, $booking->staff->location->timezone),
            );

        $this->notifyMembers($this->bookingMembers($booking), $message, (int) $booking->getKey());
    }

    public function customerCancelledBooking(Booking $booking, ?string $reason): void
    {
        $booking->loadMissing(['customer', 'service', 'staff.location', 'resource.location']);
        $message = $booking->resource !== null
            ? \sprintf(
                'Отмена бронирования №%d по инициативе клиента %s: %s.',
                $booking->getKey(),
                $booking->customer?->name ?? 'неизвестен',
                $this->bookingSummary($booking),
            )
            : \sprintf(
                'Отмена записи №%d по инициативе клиента %s: %s, %s — %s.',
                $booking->getKey(),
                $booking->customer?->name ?? 'неизвестен',
                $booking->service->name,
                $booking->staff->display_name,
                $this->formatDate($booking->starts_at, $booking->staff->location->timezone),
            );
        if ($reason !== null && trim($reason) !== '') {
            $message .= "\nПричина: ".trim($reason);
        }

        $this->notifyMembers($this->bookingMembers($booking), $message, (int) $booking->getKey());
    }

    public function bookingRescheduled(
        Booking $booking,
        DateTimeInterface $previousStartsAt,
        ?string $reason,
    ): void {
        $booking->loadMissing(['customer', 'service', 'staff.location', 'resource.location']);
        if ($booking->resource !== null) {
            $timezone = $this->bookingLocation($booking)->timezone;
            $message = \sprintf(
                'Перенос бронирования №%d: клиент %s, %s — %s → %s.',
                $booking->getKey(),
                $booking->customer?->name ?? 'неизвестен',
                $booking->resource->name,
                $this->formatDate($previousStartsAt, $timezone),
                $this->formatDate($booking->starts_at, $timezone),
            );
        } else {
            $message = \sprintf(
                'Перенос записи №%d: клиент %s, %s — %s → %s.',
                $booking->getKey(),
                $booking->customer?->name ?? 'неизвестен',
                $booking->service->name,
                $this->formatDate($previousStartsAt, $booking->staff->location->timezone),
                $this->formatDate($booking->starts_at, $booking->staff->location->timezone),
            );
        }
        if ($reason !== null && trim($reason) !== '') {
            $message .= "\nПричина: ".trim($reason);
        }

        UserNotification::query()->create([
            'user_id' => $booking->getAttribute('customer_id'),
            'booking_id' => $booking->getKey(),
            'message' => $message,
            'created_at' => now(),
        ]);
        $this->notifyMembers($this->bookingMembers($booking), $message, (int) $booking->getKey());
    }

    public function organizationFrozen(string $reason): void
    {
        $message = 'Сайт организации заморожен.';
        if (trim($reason) !== '') {
            $message .= "\nПричина: ".trim($reason);
        }

        $this->notifyMembers(
            Membership::query()->where('role', Role::Owner->value)->get(),
            $message,
        );
    }

    public function organizationUnfrozen(): void
    {
        $this->notifyMembers(
            Membership::query()->where('role', Role::Owner->value)->get(),
            'Сайт организации разморожен.',
        );
    }

    public function customerChatMessage(SupportTicket $ticket, int $senderId, string $body): void
    {
        $ticket->loadMissing('requester');
        $customerName = (string) ($ticket->requester?->name ?? 'клиента');
        $members = Membership::query()
            ->whereIn('role', [Role::Owner->value, Role::Manager->value, Role::Staff->value])
            ->where('user_id', '!=', $senderId)
            ->get();
        $this->sendTelegramToMembers(
            $members,
            'Новое сообщение от '.$customerName.': '
                .mb_substr(trim($body), 0, 1800),
        );
    }

    /**
     * @return Collection<int, Membership>
     */
    private function bookingMembers(Booking $booking): Collection
    {
        $booking->loadMissing('staff');
        $staffUserId = $booking->staff?->getAttribute('user_id');
        $query = $this->organizationManagers();
        if ($staffUserId !== null) {
            $query->push(
                ...Membership::query()
                    ->where('user_id', $staffUserId)
                    ->where('role', Role::Staff->value)
                    ->get(),
            );
        }

        return $query->unique('user_id')->values();
    }

    /**
     * @return Collection<int, Membership>
     */
    private function organizationManagers(): Collection
    {
        return Membership::query()
            ->whereIn('role', [Role::Owner->value, Role::Manager->value])
            ->get();
    }

    /**
     * @param  Collection<int, Membership>  $members
     */
    private function notifyMembers(Collection $members, string $message, ?int $bookingId = null): void
    {
        foreach ($members as $membership) {
            UserNotification::query()->create([
                'user_id' => $membership->getAttribute('user_id'),
                'booking_id' => $bookingId,
                'message' => $message,
                'created_at' => now(),
            ]);
        }
        $this->sendTelegramToMembers($members, $message);
    }

    /**
     * @param  Collection<int, Membership>  $members
     */
    private function sendTelegramToMembers(Collection $members, string $message): void
    {
        $tenantId = (int) app('currentTenant')->getKey();
        foreach ($members as $membership) {
            if (! $membership->telegram_notifications_enabled) {
                continue;
            }

            SendTenantTelegramMessage::dispatch(
                $tenantId,
                (int) $membership->getAttribute('user_id'),
                $message,
            )->afterCommit();
        }
    }

    private function formatDate(DateTimeInterface $date, string $timezone): string
    {
        return CarbonImmutable::instance($date)
            ->setTimezone($timezone)
            ->format('d.m.Y H:i');
    }

    private function bookingSummary(Booking $booking): string
    {
        $timezone = $this->bookingLocation($booking)->timezone;
        $item = $booking->resource?->name
            ?? "{$booking->service->name}, {$booking->staff->display_name}";

        return $item.' — '.$this->formatDate($booking->starts_at, $timezone);
    }

    private function bookingLocation(Booking $booking): Location
    {
        return $booking->resource?->location ?? $booking->staff->location;
    }
}
