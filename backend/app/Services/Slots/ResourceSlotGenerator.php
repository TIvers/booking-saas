<?php

declare(strict_types=1);

namespace App\Services\Slots;

use App\Models\Booking;
use App\Models\LocationScheduleClosure;
use App\Models\LocationWorkSchedule;
use App\Models\Resource;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class ResourceSlotGenerator
{
    private const STEP_MINUTES = 30;

    /**
     * @return list<int>
     */
    public function durationOptions(Resource $resource, CarbonImmutable $date): array
    {
        $schedule = $this->scheduleForDay($resource, $date);
        if ($schedule === null) {
            return [];
        }

        $start = CarbonImmutable::parse(
            $schedule['day'].' '.$schedule['work_start'],
            $schedule['timezone'],
        );
        $end = CarbonImmutable::parse(
            $schedule['day'].' '.$schedule['work_end'],
            $schedule['timezone'],
        );
        $maxMinutes = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);

        if ($schedule['break_start'] !== null && $schedule['break_end'] !== null) {
            $breakStart = CarbonImmutable::parse(
                $schedule['day'].' '.$schedule['break_start'],
                $schedule['timezone'],
            );
            $breakEnd = CarbonImmutable::parse(
                $schedule['day'].' '.$schedule['break_end'],
                $schedule['timezone'],
            );
            $maxMinutes = max(
                intdiv($breakStart->getTimestamp() - $start->getTimestamp(), 60),
                intdiv($end->getTimestamp() - $breakEnd->getTimestamp(), 60),
            );
        }

        $maxMinutes = intdiv($maxMinutes, self::STEP_MINUTES) * self::STEP_MINUTES;

        return $maxMinutes < self::STEP_MINUTES
            ? []
            : range(self::STEP_MINUTES, $maxMinutes, self::STEP_MINUTES);
    }

    /**
     * @return list<Slot>
     */
    public function forDay(
        Resource $resource,
        CarbonImmutable $date,
        int $durationMinutes,
        ?CarbonImmutable $now = null,
        ?int $excludeBookingId = null,
    ): array {
        if (
            $durationMinutes < self::STEP_MINUTES
            || $durationMinutes % self::STEP_MINUTES !== 0
        ) {
            throw ValidationException::withMessages([
                'duration_min' => ['Длительность должна быть кратна 30 минутам.'],
            ]);
        }

        $schedule = $this->scheduleForDay($resource, $date);
        if ($schedule === null || ! in_array($durationMinutes, $this->durationOptions($resource, $date), true)) {
            return [];
        }

        $localStart = CarbonImmutable::parse($schedule['day'], $schedule['timezone'])->startOfDay();
        $localEnd = $localStart->addDay();
        $busy = Booking::query()
            ->active()
            ->where('resource_id', $resource->getKey())
            ->when(
                $excludeBookingId !== null,
                fn ($query) => $query->where('bookings.id', '<>', $excludeBookingId),
            )
            ->where('starts_at', '<', $localEnd->utc())
            ->where('ends_at', '>', $localStart->utc())
            ->get(['starts_at', 'ends_at'])
            ->map(static fn (Booking $booking): TimeInterval => new TimeInterval(
                CarbonImmutable::instance($booking->starts_at)->utc(),
                CarbonImmutable::instance($booking->ends_at)->utc(),
            ))
            ->all();

        $tenant = app('currentTenant');
        $generator = new SlotGenerator(
            stepMinutes: self::STEP_MINUTES,
            minLeadMinutes: (int) (
                $tenant->booking_lead_time_minutes
                ?? config('booking.min_lead_minutes')
            ),
        );

        return $generator->compute(
            date: $localStart,
            timezone: $schedule['timezone'],
            workRanges: [[$schedule['work_start'], $schedule['work_end']]],
            breakRanges: $schedule['break_start'] !== null && $schedule['break_end'] !== null
                ? [[$schedule['break_start'], $schedule['break_end']]]
                : [],
            busy: $busy,
            durationMinutes: $durationMinutes,
            bufferMinutes: 0,
            now: $now ?? CarbonImmutable::now('UTC'),
        );
    }

    /**
     * @return array{
     *     day: string,
     *     timezone: string,
     *     work_start: string,
     *     work_end: string,
     *     break_start: ?string,
     *     break_end: ?string
     * }|null
     */
    private function scheduleForDay(Resource $resource, CarbonImmutable $date): ?array
    {
        $resource->loadMissing('location');
        $location = $resource->location;
        if (! $resource->is_active || ! $location->is_active) {
            return null;
        }

        $localDate = CarbonImmutable::parse($date->format('Y-m-d'), $location->timezone)->startOfDay();
        $day = $localDate->toDateString();
        $weekday = $localDate->dayOfWeekIso;

        if (
            LocationScheduleClosure::query()
                ->where('location_id', $location->getKey())
                ->whereDate('date', $day)
                ->exists()
        ) {
            return null;
        }

        $schedule = $location->workSchedules()->where('weekday', $weekday)->first();
        if ($schedule === null) {
            $default = LocationWorkSchedule::defaultWeek()[$weekday - 1];
            if ($default['is_closed']) {
                return null;
            }

            return [
                'day' => $day,
                'timezone' => $location->timezone,
                'work_start' => $default['start_time'],
                'work_end' => $default['end_time'],
                'break_start' => null,
                'break_end' => null,
            ];
        }

        if ($schedule->is_closed || $schedule->start_time === null || $schedule->end_time === null) {
            return null;
        }

        return [
            'day' => $day,
            'timezone' => $location->timezone,
            'work_start' => (string) $schedule->start_time,
            'work_end' => (string) $schedule->end_time,
            'break_start' => $schedule->lunch_start_time === null ? null : (string) $schedule->lunch_start_time,
            'break_end' => $schedule->lunch_end_time === null ? null : (string) $schedule->lunch_end_time,
        ];
    }
}
