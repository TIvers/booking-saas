<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\BookingTemplate;
use App\Models\Booking;
use App\Models\Resource;
use App\Models\Resource as BookableResource;
use App\Models\Tenant;
use App\Services\Slots\ResourceSlotGenerator;
use App\Services\Slots\Slot;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ResourceController
{
    private const MAX_CENTS = 375000000000000;

    private const MAX_CAPACITY = 100;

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

    public function manageIndex(Request $request): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        /** @var Collection<int, BookableResource> $resources */
        $resources = Resource::query()->with('location')->orderBy('name')->get();
        foreach ($resources as $resource) {
            $resource->setAttribute(
                'photo_url',
                $this->resourcePhotoUrl($tenant, $resource),
            );
        }

        return response()->json([
            'data' => $resources,
        ]);
    }

    public function uploadTablePhoto(Request $request, Resource $resource): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        abort_unless(
            ($tenant->settings['booking_template'] ?? null) === BookingTemplate::Restaurant->value,
            Response::HTTP_NOT_FOUND,
        );
        $data = $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);
        $newPath = $data['image']->storeAs(
            $this->tablePhotoDirectory($tenant, $resource),
            (string) Str::uuid(),
            'local',
        );
        if ($newPath === false) {
            abort(500, 'Не удалось сохранить фотографию столика.');
        }

        try {
            $oldPath = DB::transaction(function () use ($resource, $newPath): ?string {
                $lockedResource = Resource::query()
                    ->lockForUpdate()
                    ->findOrFail($resource->getKey());
                $oldPath = $lockedResource->photo_path;
                $lockedResource->photo_path = $newPath;
                $lockedResource->save();

                return \is_string($oldPath) ? $oldPath : null;
            });
        } catch (Throwable $exception) {
            if (
                Storage::disk('local')->exists($newPath)
                && ! Storage::disk('local')->delete($newPath)
            ) {
                Log::warning('Unable to remove a failed restaurant table photo upload.', [
                    'resource_id' => $resource->getKey(),
                    'tenant_id' => $tenant->getKey(),
                ]);
            }

            throw $exception;
        }

        if (
            $oldPath !== null
            && Storage::disk('local')->exists($oldPath)
            && ! Storage::disk('local')->delete($oldPath)
        ) {
            Log::warning('Unable to remove a replaced restaurant table photo.', [
                'resource_id' => $resource->getKey(),
                'tenant_id' => $tenant->getKey(),
            ]);
        }

        return response()->json([
            'data' => [
                'photo_url' => $this->resourcePhotoUrl($tenant, $resource->refresh()),
            ],
        ], Response::HTTP_CREATED);
    }

    public function deleteTablePhoto(Request $request, Resource $resource): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        abort_unless(
            ($tenant->settings['booking_template'] ?? null) === BookingTemplate::Restaurant->value,
            Response::HTTP_NOT_FOUND,
        );
        $oldPath = DB::transaction(function () use ($resource): ?string {
            $lockedResource = Resource::query()
                ->lockForUpdate()
                ->findOrFail($resource->getKey());
            $oldPath = $lockedResource->photo_path;
            $lockedResource->photo_path = null;
            $lockedResource->save();

            return \is_string($oldPath) ? $oldPath : null;
        });

        if (
            $oldPath !== null
            && Storage::disk('local')->exists($oldPath)
            && ! Storage::disk('local')->delete($oldPath)
        ) {
            abort(500, 'Не удалось удалить фотографию столика.');
        }

        return response()->json(['data' => ['photo_url' => null]]);
    }

    public function tablePhoto(string $slug, int $resourceId): StreamedResponse
    {
        $tenantId = DB::table('tenant_slug_directory')
            ->where('slug', $slug)
            ->value('tenant_id');
        abort_if($tenantId === null, Response::HTTP_NOT_FOUND);

        try {
            $photo = DB::transaction(function () use ($tenantId, $resourceId): array {
                DB::select(
                    "select set_config('app.tenant_id', ?, true)",
                    [(string) $tenantId],
                );
                $tenant = Tenant::query()
                    ->whereNull('archived_at')
                    ->where('is_frozen', false)
                    ->find($tenantId);
                abort_if(
                    $tenant === null
                    || ($tenant->settings['booking_template'] ?? null) !== BookingTemplate::Restaurant->value,
                    Response::HTTP_NOT_FOUND,
                );
                app()->instance('currentTenant', $tenant);
                $resource = Resource::query()
                    ->where('is_active', true)
                    ->find($resourceId);
                abort_if($resource === null || ! \is_string($resource->photo_path), Response::HTTP_NOT_FOUND);

                return [
                    'path' => $resource->photo_path,
                ];
            });
        } finally {
            app()->forgetInstance('currentTenant');
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('local');
        abort_unless($disk->exists($photo['path']), Response::HTTP_NOT_FOUND);

        return $disk->response($photo['path'], null, [
            'Cache-Control' => 'public, max-age=3600',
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

    public function restaurantAvailability(
        Request $request,
        ResourceSlotGenerator $generator,
    ): JsonResponse {
        $tenant = $request->attributes->get('tenant');
        abort_unless(
            ($tenant->settings['booking_template'] ?? null) === BookingTemplate::Restaurant->value,
            404,
        );

        $tenantId = (int) $tenant->getKey();
        $allowTableSelection = (bool) ($tenant->settings['allow_customer_table_selection'] ?? false);
        $data = $request->validate([
            'location_id' => [
                'required',
                'integer',
                Rule::exists('locations', 'id')
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true),
            ],
            'guest_count' => ['required', 'integer', 'between:1,'.self::MAX_CAPACITY],
            'date' => ['required', 'date_format:Y-m-d'],
            'resource_id' => $allowTableSelection
                ? ['sometimes', 'integer', 'min:1']
                : ['prohibited'],
        ]);
        $durationMinutes = $tenant->restaurantSeatingDurationMinutes();

        if ($tenant->is_frozen || $tenant->archived_at !== null) {
            return response()->json([
                'data' => [
                    'duration_min' => $durationMinutes,
                    'allow_table_selection' => $allowTableSelection,
                    'tables' => [],
                    'slots' => [],
                ],
            ]);
        }

        $resources = Resource::query()
            ->with('location')
            ->where('location_id', $data['location_id'])
            ->where('is_active', true)
            ->whereHas('location', fn ($query) => $query->where('is_active', true))
            ->orderBy('capacity')
            ->orderBy('id')
            ->get();

        $selectedResource = isset($data['resource_id'])
            ? $resources->firstWhere('id', (int) $data['resource_id'])
            : null;
        if (
            isset($data['resource_id'])
            && (
                $selectedResource === null
                || (int) $selectedResource->capacity < (int) $data['guest_count']
            )
        ) {
            throw ValidationException::withMessages([
                'resource_id' => ['Выбранный столик недоступен для этого филиала или количества гостей.'],
            ]);
        }

        $slotsByStart = [];
        $tables = [];
        foreach ($resources as $resource) {
            $date = CarbonImmutable::parse($data['date'], $resource->location->timezone);
            $isSuitableForParty = (int) $resource->capacity >= (int) $data['guest_count'];
            $resourceSlots = $isSuitableForParty
                ? $generator->forDay($resource, $date, $durationMinutes)
                : [];
            if ($allowTableSelection) {
                $tables[] = [
                    'id' => (int) $resource->getKey(),
                    'name' => $resource->name,
                    'capacity' => (int) $resource->capacity,
                    'table_shape' => $resource->table_shape,
                    'layout_column' => $resource->layout_column,
                    'layout_row' => $resource->layout_row,
                    'photo_url' => $this->resourcePhotoUrl($tenant, $resource),
                    'is_suitable_for_party' => $isSuitableForParty,
                    'is_available' => $isSuitableForParty && $resourceSlots !== [],
                ];
            }

            if (isset($data['resource_id']) && (int) $data['resource_id'] !== (int) $resource->getKey()) {
                continue;
            }

            foreach ($resourceSlots as $slot) {
                $slotsByStart[$slot->startsAt->utc()->getTimestamp()] = $slot->toArray();
            }
        }
        ksort($slotsByStart, SORT_NUMERIC);

        return response()->json([
            'data' => [
                'duration_min' => $durationMinutes,
                'allow_table_selection' => $allowTableSelection,
                'tables' => $tables,
                'slots' => array_values($slotsByStart),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $this->ensureDepositWithinMinimumPrice($data);
        $this->ensureLayoutPositionAvailable($data);

        $data['deposit_cents'] ??= 0;
        $data['is_active'] ??= true;
        try {
            $resource = Resource::query()->create($data);
        } catch (QueryException $exception) {
            if (
                ($exception->errorInfo[0] ?? (string) $exception->getCode()) === '23505'
                && str_contains($exception->errorInfo[2] ?? '', 'resources_layout_position_unique')
            ) {
                throw ValidationException::withMessages([
                    'layout_column' => ['Это место на плане уже занято другим столиком.'],
                ]);
            }

            throw $exception;
        }

        $resource->load('location');
        $resource->setAttribute(
            'photo_url',
            $this->resourcePhotoUrl($request->attributes->get('tenant'), $resource),
        );

        return response()->json(['data' => $resource], 201);
    }

    public function update(Request $request, Resource $resource): JsonResponse
    {
        $data = $request->validate($this->rules(updating: true));
        $this->ensureDepositWithinMinimumPrice($data, $resource);
        $this->ensureLayoutPositionAvailable($data, $resource);

        if (\array_key_exists('capacity', $data)) {
            $futureGuestBookings = $resource->bookings()
                ->active()
                ->where('ends_at', '>', now())
                ->whereNotNull('guest_count');
            if ($data['capacity'] !== null) {
                $futureGuestBookings->where('guest_count', '>', (int) $data['capacity']);
            }

            if ($futureGuestBookings->exists()) {
                throw ValidationException::withMessages([
                    'capacity' => ['Нельзя уменьшить вместимость ниже числа гостей в активных бронированиях.'],
                ]);
            }
        }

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

        try {
            $resource->update($data);
        } catch (QueryException $exception) {
            if (
                ($exception->errorInfo[0] ?? (string) $exception->getCode()) === '23505'
                && str_contains($exception->errorInfo[2] ?? '', 'resources_layout_position_unique')
            ) {
                throw ValidationException::withMessages([
                    'layout_column' => ['Это место на плане уже занято другим столиком.'],
                ]);
            }

            throw $exception;
        }

        $resource->refresh()->load('location');
        $resource->setAttribute(
            'photo_url',
            $this->resourcePhotoUrl($request->attributes->get('tenant'), $resource),
        );

        return response()->json(['data' => $resource]);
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
        /** @var Tenant $tenant */
        $tenant = app('currentTenant');
        $tenantId = (int) $tenant->getKey();
        $isRestaurant = ($tenant->settings['booking_template'] ?? null) === BookingTemplate::Restaurant->value;
        $capacityRules = [
            $updating ? 'sometimes' : ($isRestaurant ? 'required' : 'sometimes'),
        ];
        if (! $isRestaurant) {
            $capacityRules[] = 'nullable';
        }
        $capacityRules[] = 'integer';
        $capacityRules[] = 'between:1,'.self::MAX_CAPACITY;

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
            'capacity' => $capacityRules,
            'layout_column' => [
                'sometimes',
                'nullable',
                'integer',
                'between:0,7',
            ],
            'layout_row' => [
                'sometimes',
                'nullable',
                'integer',
                'between:0,100',
            ],
            'table_shape' => [
                'sometimes',
                'nullable',
                Rule::in(['round', 'rectangle']),
            ],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function ensureLayoutPositionAvailable(array $data, ?Resource $resource = null): void
    {
        $column = \array_key_exists('layout_column', $data)
            ? $data['layout_column']
            : $resource?->layout_column;
        $row = \array_key_exists('layout_row', $data)
            ? $data['layout_row']
            : $resource?->layout_row;
        $locationId = $data['location_id'] ?? $resource?->location_id;

        if (($column === null) !== ($row === null)) {
            throw ValidationException::withMessages([
                'layout_column' => ['Координаты столика нужно задавать вместе.'],
            ]);
        }

        if ($column === null || $locationId === null) {
            return;
        }

        $query = Resource::query()
            ->where('location_id', $locationId)
            ->where('layout_column', $column)
            ->where('layout_row', $row);
        if ($resource !== null) {
            $query->where('id', '<>', $resource->getKey());
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'layout_column' => ['Это место на плане уже занято другим столиком.'],
            ]);
        }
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

    private function resourcePhotoUrl(Tenant $tenant, Resource $resource): ?string
    {
        if (! \is_string($resource->photo_path)) {
            return null;
        }

        $photoVersion = basename($resource->photo_path);

        return "/api/v1/directory/{$tenant->slug}/table-photos/{$resource->getKey()}?v="
            .rawurlencode($photoVersion);
    }

    private function tablePhotoDirectory(Tenant $tenant, Resource $resource): string
    {
        return "restaurant-table-photos/{$tenant->getKey()}/{$resource->getKey()}";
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
