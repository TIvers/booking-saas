<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Booking\CancelBookingAction;
use App\Actions\Booking\CompleteBookingAction;
use App\Actions\Booking\ConfirmBookingAction;
use App\Actions\Booking\CreateBookingAction;
use App\Actions\Booking\CreateResourceBookingAction;
use App\Actions\Booking\RescheduleBookingAction;
use App\Actions\Payment\RefundPaymentAction;
use App\Enums\BookingStatus;
use App\Enums\BookingTemplate;
use App\Enums\Role;
use App\Exceptions\SlotAlreadyTakenException;
use App\Models\Booking;
use App\Models\Membership;
use App\Models\Resource;
use App\Models\Service;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BookingController
{
    public function index(Request $request): JsonResponse
    {
        $membership = $this->membership($request);
        $filters = $request->validate([
            'status' => ['sometimes', Rule::enum(BookingStatus::class)],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        if (isset($filters['from'], $filters['to']) && $filters['to'] < $filters['from']) {
            throw ValidationException::withMessages([
                'to' => ['The end date must be on or after the start date.'],
            ]);
        }

        $relations = ['service', 'staff.location', 'resource.location', 'customer'];
        if ($membership->role !== Role::Staff) {
            $relations[] = 'changes.actor:id,name';
        }
        $query = Booking::query()->with($relations)->orderByDesc('starts_at');

        if ($membership->role === Role::Customer) {
            $query->where('customer_id', $request->user()->getAuthIdentifier());
        } elseif ($membership->role === Role::Staff) {
            $staffIds = Staff::query()
                ->where('user_id', $request->user()->getAuthIdentifier())
                ->where('is_active', true)
                ->pluck('id');
            $query->whereIn('staff_id', $staffIds);
        } elseif (! $membership->role->canManageTenant()) {
            abort(403);
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['from'])) {
            $query->where(
                'starts_at',
                '>=',
                CarbonImmutable::parse(
                    $filters['from'],
                    $request->attributes->get('tenant')->timezone,
                )->startOfDay()->utc(),
            );
        }

        if (isset($filters['to'])) {
            $query->where(
                'starts_at',
                '<',
                CarbonImmutable::parse(
                    $filters['to'],
                    $request->attributes->get('tenant')->timezone,
                )->addDay()->startOfDay()->utc(),
            );
        }

        $page = $query->paginate((int) ($filters['per_page'] ?? 25));

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function store(
        Request $request,
        CreateBookingAction $action,
        CreateResourceBookingAction $resourceAction,
    ): JsonResponse {
        $tenant = $request->attributes->get('tenant');
        abort_unless(
            $this->membership($request)->role === Role::Customer,
            403,
            'Создавать записи могут только клиенты.',
        );

        $tenantId = (int) $tenant->getKey();
        $bookingTemplate = $tenant->settings['booking_template'] ?? BookingTemplate::ServiceFirst->value;
        if ($bookingTemplate === BookingTemplate::Restaurant->value) {
            $allowTableSelection = (bool) ($tenant->settings['allow_customer_table_selection'] ?? false);
            $data = $request->validate([
                'location_id' => [
                    'required',
                    'integer',
                    Rule::exists('locations', 'id')
                        ->where('tenant_id', $tenantId)
                        ->where('is_active', true),
                ],
                'guest_count' => ['required', 'integer', 'between:1,100'],
                'starts_at' => $this->startsAtRules(),
                'resource_id' => $allowTableSelection
                    ? ['sometimes', 'integer', 'min:1']
                    : ['prohibited'],
                'duration_min' => ['prohibited'],
                'staff_id' => ['prohibited'],
                'service_id' => ['prohibited'],
                'any_staff' => ['prohibited'],
            ]);

            $resourceQuery = Resource::query()
                ->where('location_id', $data['location_id'])
                ->where('is_active', true)
                ->where('capacity', '>=', $data['guest_count'])
                ->whereHas('location', fn ($query) => $query->where('is_active', true));
            if (isset($data['resource_id'])) {
                $resourceQuery->whereKey($data['resource_id']);
            }
            $resources = $resourceQuery
                ->orderBy('capacity')
                ->orderBy('id')
                ->get();

            if ($resources->isEmpty()) {
                $field = isset($data['resource_id']) ? 'resource_id' : 'guest_count';
                throw ValidationException::withMessages([
                    $field => [
                        isset($data['resource_id'])
                            ? 'Выбранный столик недоступен для этого филиала или количества гостей.'
                            : 'В выбранном заведении нет столиков на это количество гостей.',
                    ],
                ]);
            }

            $booking = null;
            foreach ($resources as $resource) {
                try {
                    $booking = $resourceAction->execute(
                        $request->user(),
                        $resource,
                        CarbonImmutable::parse($data['starts_at'])->utc(),
                        $tenant->restaurantSeatingDurationMinutes(),
                        (int) $data['guest_count'],
                    );
                    break;
                } catch (SlotAlreadyTakenException) {
                    continue;
                }
            }

            if ($booking === null) {
                throw new SlotAlreadyTakenException;
            }

            return response()->json([
                'data' => $this->withRelations($booking, $this->membership($request)->role),
            ], 201);
        }

        if ($bookingTemplate === BookingTemplate::ResourceFirst->value) {
            $data = $request->validate([
                'resource_id' => [
                    'required',
                    'integer',
                    Rule::exists('resources', 'id')
                        ->where('tenant_id', $tenantId)
                        ->where('is_active', true),
                ],
                'duration_min' => ['required', 'integer', 'between:30,1440'],
                'starts_at' => $this->startsAtRules(),
                'staff_id' => ['prohibited'],
                'service_id' => ['prohibited'],
                'location_id' => ['prohibited'],
                'any_staff' => ['prohibited'],
                'guest_count' => ['prohibited'],
            ]);
            if ($data['duration_min'] % 30 !== 0) {
                throw ValidationException::withMessages([
                    'duration_min' => ['Длительность должна быть кратна 30 минутам.'],
                ]);
            }

            $booking = $resourceAction->execute(
                $request->user(),
                Resource::query()->findOrFail($data['resource_id']),
                CarbonImmutable::parse($data['starts_at'])->utc(),
                (int) $data['duration_min'],
            );

            return response()->json([
                'data' => $this->withRelations($booking, $this->membership($request)->role),
            ], 201);
        }

        $anyStaff = $request->boolean('any_staff');
        $anyStaffTemplate = $bookingTemplate
            === BookingTemplate::AnyAvailable->value;
        if ($anyStaff !== $anyStaffTemplate) {
            throw ValidationException::withMessages([
                'any_staff' => ['Выбор специалиста должен соответствовать шаблону онлайн-записи организации.'],
            ]);
        }

        $data = $request->validate([
            'any_staff' => ['sometimes', 'boolean'],
            'staff_id' => [
                $anyStaff ? 'nullable' : 'required',
                'integer',
                Rule::exists('staff', 'id')
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true),
            ],
            'location_id' => [
                $anyStaff ? 'required' : 'nullable',
                'integer',
                Rule::exists('locations', 'id')
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true),
            ],
            'service_id' => [
                'required',
                'integer',
                Rule::exists('services', 'id')
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true),
            ],
            'starts_at' => $this->startsAtRules(),
            'guest_count' => ['prohibited'],
        ]);

        $service = Service::query()->findOrFail($data['service_id']);
        $startsAt = CarbonImmutable::parse($data['starts_at'])->utc();

        if ($anyStaff) {
            $staffMembers = Staff::query()
                ->where('location_id', $data['location_id'])
                ->where('is_active', true)
                ->whereHas('services', fn ($query) => $query->where('services.id', $service->getKey()))
                ->orderBy('id')
                ->get();

            if ($staffMembers->isEmpty()) {
                throw ValidationException::withMessages([
                    'service_id' => ['В выбранном филиале нет специалистов для этой услуги.'],
                ]);
            }

            $booking = null;
            foreach ($staffMembers as $staffMember) {
                try {
                    $booking = $action->execute(
                        $request->user(),
                        $service,
                        $staffMember,
                        $startsAt,
                    );
                    break;
                } catch (SlotAlreadyTakenException) {
                    continue;
                }
            }

            if ($booking === null) {
                throw new SlotAlreadyTakenException;
            }
        } else {
            $booking = $action->execute(
                $request->user(),
                $service,
                Staff::query()->findOrFail($data['staff_id']),
                $startsAt,
            );
        }

        return response()->json([
            'data' => $this->withRelations($booking, $this->membership($request)->role),
        ], 201);
    }

    public function show(Request $request, Booking $booking): JsonResponse
    {
        $membership = $this->authorizeBooking($request, $booking);

        return response()->json(['data' => $this->withRelations($booking, $membership->role)]);
    }

    public function confirm(
        Request $request,
        Booking $booking,
        ConfirmBookingAction $action,
    ): JsonResponse {
        $membership = $this->membership($request);

        return response()->json([
            'data' => $this->withRelations($action->execute($booking), $membership->role),
        ]);
    }

    public function complete(
        Request $request,
        Booking $booking,
        CompleteBookingAction $action,
    ): JsonResponse {
        $membership = $this->authorizeBooking($request, $booking);
        abort_unless(
            $membership->role->canManageTenant() || $membership->role === Role::Staff,
            403,
        );

        return response()->json([
            'data' => $this->withRelations($action->execute($booking), $membership->role),
        ]);
    }

    public function cancel(
        Request $request,
        Booking $booking,
        CancelBookingAction $action,
        RefundPaymentAction $refundAction,
    ): JsonResponse {
        $membership = $this->authorizeBooking($request, $booking);
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $result = $action->execute(
            $booking,
            $membership->role === Role::Customer,
            (int) $request->user()->getAuthIdentifier(),
            $data['reason'] ?? null,
        );
        $refundStarted = false;

        if (
            config('payments.driver') === 'yookassa'
            && $result['refund_due_cents'] > 0
        ) {
            $payment = $result['booking']->payment()->where('provider', 'yookassa')->first();

            if ($payment !== null) {
                $refundAction->execute(
                    $payment,
                    $result['refund_due_cents'],
                    (int) $request->user()->getAuthIdentifier(),
                );
                $refundStarted = true;
            }
        }

        return response()->json([
            'data' => [
                'booking' => $this->withRelations($result['booking'], $membership->role),
                'cancellation' => [
                    'retained_deposit_cents' => $result['retained_deposit_cents'],
                    'refund_due_cents' => $result['refund_due_cents'],
                    'refund_started' => $refundStarted,
                ],
            ],
        ]);
    }

    public function reschedule(
        Request $request,
        Booking $booking,
        RescheduleBookingAction $action,
    ): JsonResponse {
        $membership = $this->authorizeBooking($request, $booking);
        $data = $request->validate([
            'starts_at' => $this->startsAtRules(),
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $booking = $action->execute(
            $booking,
            CarbonImmutable::parse($data['starts_at'])->utc(),
            (int) $request->user()->getAuthIdentifier(),
            $data['reason'] ?? null,
            $membership->role,
        );

        return response()->json(['data' => $this->withRelations($booking, $membership->role)]);
    }

    /**
     * @return list<mixed>
     */
    private function startsAtRules(): array
    {
        return [
            'required',
            'date',
            function (string $attribute, mixed $value, callable $fail): void {
                if (! is_string($value) || preg_match('/(?:Z|[+-]\d{2}:\d{2})$/i', $value) !== 1) {
                    $fail('The start time must include a UTC offset.');
                }
            },
        ];
    }

    private function membership(Request $request): Membership
    {
        return Membership::query()
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->firstOrFail();
    }

    private function authorizeBooking(Request $request, Booking $booking): Membership
    {
        $membership = $this->membership($request);

        if ($membership->role->canManageTenant()) {
            return $membership;
        }

        if (
            $membership->role === Role::Customer
            && (int) $booking->customer_id === (int) $request->user()->getAuthIdentifier()
        ) {
            return $membership;
        }

        if (
            $membership->role === Role::Staff
            && Staff::query()
                ->where('id', $booking->staff_id)
                ->where('user_id', $request->user()->getAuthIdentifier())
                ->where('is_active', true)
                ->exists()
        ) {
            return $membership;
        }

        abort(403);
    }

    private function withRelations(Booking $booking, Role $viewerRole): Booking
    {
        $relations = ['service', 'staff.location', 'resource.location', 'customer'];
        $relations[] = 'payment.disputes';
        if ($viewerRole !== Role::Staff) {
            $relations[] = 'changes.actor:id,name';
        }

        return $booking->load($relations);
    }
}
