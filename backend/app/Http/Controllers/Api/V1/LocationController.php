<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Booking\CancelBookingAction;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Location;
use App\Models\LocationWorkSchedule;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LocationController
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Location::query()
                ->with(['workSchedules' => fn ($query) => $query
                    ->orderBy('weekday')
                    ->select([
                        'id',
                        'location_id',
                        'weekday',
                        'is_closed',
                        'start_time',
                        'end_time',
                        'lunch_start_time',
                        'lunch_end_time',
                    ])])
                ->orderBy('name')
                ->get()
                ->map(static function (Location $location): array {
                    $data = $location->toArray();
                    $data['work_schedules'] = $location->workSchedules->isEmpty()
                        ? LocationWorkSchedule::defaultWeek()
                        : $location->workSchedules->map(static fn (LocationWorkSchedule $schedule): array => [
                            'weekday' => $schedule->weekday,
                            'is_closed' => $schedule->is_closed,
                            'start_time' => $schedule->start_time,
                            'end_time' => $schedule->end_time,
                            'lunch_start_time' => $schedule->lunch_start_time,
                            'lunch_end_time' => $schedule->lunch_end_time,
                        ])->all();

                    return $data;
                }),
        ]);
    }

    public function show(Location $location): JsonResponse
    {
        return response()->json(['data' => $location]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:2000'],
            'timezone' => ['sometimes', 'required', 'timezone', 'max:64'],
            'latitude' => ['required_with:longitude', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['required_with:latitude', 'nullable', 'numeric', 'between:-180,180'],
        ]);
        $data['timezone'] ??= 'UTC';

        $location = DB::transaction(function () use ($data): Location {
            $location = Location::query()->create($data);
            $location->workSchedules()->createMany(LocationWorkSchedule::defaultWeek());

            return $location;
        });

        return response()->json(['data' => $location], 201);
    }

    public function update(Request $request, Location $location): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'timezone' => ['sometimes', 'required', 'timezone', 'max:64'],
            'latitude' => ['sometimes', 'required_with:longitude', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'required_with:latitude', 'nullable', 'numeric', 'between:-180,180'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($data, $location, $request): void {
            $location = Location::query()->lockForUpdate()->findOrFail($location->getKey());
            $location->update($data);

            if (($data['is_active'] ?? null) === false) {
                $now = CarbonImmutable::now('UTC');
                $staffIds = Staff::query()
                    ->where('location_id', $location->getKey())
                    ->pluck('id');

                $bookings = Booking::query()
                    ->whereIn('staff_id', $staffIds)
                    ->whereIn('status', [
                        BookingStatus::Pending->value,
                        BookingStatus::Confirmed->value,
                    ])
                    ->where('starts_at', '>', $now)
                    ->get();

                foreach ($bookings as $booking) {
                    app(CancelBookingAction::class)->execute(
                        $booking,
                        false,
                        $request->user()?->getAuthIdentifier(),
                        'Локация остановила работу',
                    );
                }
            }
        });

        return response()->json(['data' => $location->refresh()]);
    }
}
