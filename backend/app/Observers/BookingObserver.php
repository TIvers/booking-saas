<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\UserNotification;
use App\Services\UserNotificationService;

class BookingObserver
{
    public function created(Booking $booking): void
    {
        $this->notifyCustomer($booking);
        app(UserNotificationService::class)->bookingCreated($booking);
    }

    public function updated(Booking $booking): void
    {
        if ($booking->wasChanged('status')) {
            $this->notifyCustomer($booking);
        }
    }

    private function notifyCustomer(Booking $booking): void
    {
        $status = $booking->status;
        $label = match ($status) {
            BookingStatus::Pending => 'ожидает оплаты',
            BookingStatus::Confirmed => 'подтверждена',
            BookingStatus::Completed => 'завершена',
            BookingStatus::Cancelled => 'отменена',
            BookingStatus::NoShow => 'отмечена как неявка',
            BookingStatus::Frozen => 'заморожена',
        };

        UserNotification::query()->create([
            'user_id' => $booking->customer_id,
            'booking_id' => $booking->getKey(),
            'message' => 'Запись №'.$booking->getKey().' '.$label.'.',
            'created_at' => now(),
        ]);
    }
}
