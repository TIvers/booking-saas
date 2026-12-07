<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Models\Booking;
use App\Models\Resource;
use App\Services\Slots\ResourceSlotGenerator;
use App\Services\Slots\Slot;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ResourceController
{
    private const MAX_CENTS = 375000000000000;

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Resource::query()
                ->with('location')
                ->where('is_active', true)
                ->whereHas('location', fn ($query) => $query->where('is_active', true))
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function manageIndex(): JsonResponse
    {
        return response()->json([
            'data' => Resource::query()->with('location')->orderBy('name')->get(),
        ]);
    }

    public function availability(
        Request $request,
        Resource $resource,
        ResourceSlotGenerator $generator,
    ): JsonResponse {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'duration_min' => ['sometimes', 'integer', 'between:30,1440'],
            'exclude_booking_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        if (
            isset($data['duration_min'])
            && $data['duration_min'] % 30 !== 0
        ) {
            throw ValidationException::withMessages([
                'duration_min' => ['Длительность должна быть кратна 30 минутам.'],
            ]);
        }

        $resource->loadMissing('location');
        $tenant = $request->attributes->get('tenant');
        if ($tenant->is_frozen || $tenant->archived_at !== null) {
            return response()->json([
                'data' => [
                    'resource' => $resource,
                    'duration_options' => [],
                    'slots' => [],
                ],
            ]);
        }

        $date = CarbonImmutable::parse($data['date'], $resource->location->timezone);
        $durationOptions = $generator->durationOptions($resource, $date);
        $slots = [];

        if (isset($data['duration_min'])) {
            $slots = array_map(
                static fn (Slot $slot): array => $slot->toArray(),
                $generator->forDay(
                    $resource,
                    $date,
                    (int) $data['duration_min'],
                    excludeBookingId: $this->validatedExcludeBookingId($request, $resource, $data),
                ),
            );
        }

        return response()->json([
            'data' => [
                'resource' => $resource,
                'duration_options' => $durationOptions,
                'slots' => $slots,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $this->ensureDepositWithinMinimumPrice($data);

        $data['deposit_cents'] ??= 0;
        $data['is_active'] ??= true;
        $resource = Resource::query()->create($data);

        return response()->json(['data' => $resource->load('location')], 201);
    }

    public function update(Request $request, Resource $resource): JsonResponse
    {
        $data = $request->validate($this->rules(updating: true));
        $this->ensureDepositWithinMinimumPrice($data, $resource);

        if (
            isset($data['location_id'])
            && (int) $data['location_id'] !== (int) $resource->location_id
            && $resource->bookings()
                ->active()
                ->where('ends_at', '>', now())
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'location_id' => ['Нельзя переместить ресурс, пока у него есть активные бронирования.'],
            ]);
        }

        $resource->update($data);

        return response()->json(['data' => $resource->refresh()->load('location')]);
    }

    public function destroy(Resource $resource): JsonResponse
    {
        $resource->update(['is_active' => false]);

        return response()->json(['data' => $resource->refresh()]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function rules(bool $updating = false): array
    {
        $required = $updating ? 'sometimes' : 'required';
        $tenantId = (int) app('currentTenant')->getKey();

        return [
            'location_id' => [
                $required,
                'integer',
                Rule::exists('locations', 'id')
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true),
            ],
            'name' => [$required, 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'hourly_rate_cents' => [$required, 'integer', 'between:0,'.self::MAX_CENTS],
            'deposit_cents' => ['sometimes', 'integer', 'between:0,'.self::MAX_CENTS],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function ensureDepositWithinMinimumPrice(array $data, ?Resource $resource = null): void
    {
        $rate = (int) ($data['hourly_rate_cents'] ?? $resource?->hourly_rate_cents);
        $deposit = (int) ($data['deposit_cents'] ?? $resource?->deposit_cents ?? 0);
        $minimumPrice = intdiv($rate + 1, 2);

        if ($deposit > $minimumPrice) {
            throw ValidationException::withMessages([
                'deposit_cents' => ['Предоплата не может превышать стоимость минимального слота в 30 минут.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validatedExcludeBookingId(
        Request $request,
        Resource $resource,
        array $data,
    ): ?int {
        if (! isset($data['exclude_booking_id'])) {
            return null;
        }

        $bookingId = (int) $data['exclude_booking_id'];
        $booking = Booking::query()->active()->find($bookingId);
        abort_unless(
            $booking !== null
            && (int) $booking->resource_id === (int) $resource->getKey()
            && (int) $booking->customer_id === (int) $request->user()?->getAuthIdentifier(),
            403,
        );

        return $bookingId;
    }
}
