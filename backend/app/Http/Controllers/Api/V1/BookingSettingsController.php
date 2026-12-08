<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\BookingTemplate;
use App\Enums\Role;
use App\Models\Membership;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BookingSettingsController
{
    public function show(Request $request): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');

        return response()->json(['data' => $this->settings($tenant)]);
    }

    public function update(Request $request): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        $membership = Membership::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->firstOrFail();
        abort_unless($membership->role === Role::Owner, 403);

        $data = $request->validate([
            'allow_customer_rescheduling' => ['required', 'boolean'],
            'allow_customer_table_selection' => ['sometimes', 'boolean'],
            'max_customer_reschedules' => ['nullable', 'integer', Rule::in([1, 2, 3])],
            'booking_lead_time_minutes' => ['required', 'integer', 'between:0,2147483647'],
            'booking_template' => ['sometimes', Rule::enum(BookingTemplate::class)],
            'restaurant_seating_duration_minutes' => [
                'sometimes',
                'integer',
                'between:30,360',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_numeric($value) && (int) $value % 30 !== 0) {
                        $fail('Длительность посадки должна быть кратна 30 минутам.');
                    }
                },
            ],
        ]);

        DB::transaction(function () use ($tenant, $data): void {
            $lockedTenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());
            $settings = $lockedTenant->settings ?? [];
            $currentTemplate = $settings['booking_template'] ?? BookingTemplate::ServiceFirst->value;
            $nextTemplate = $data['booking_template'] ?? $currentTemplate;

            if ($nextTemplate !== $currentTemplate) {
                $activeUpcomingBookings = $lockedTenant->bookings()
                    ->active()
                    ->where('ends_at', '>', now())
                    ->exists();

                if ($activeUpcomingBookings) {
                    throw ValidationException::withMessages([
                        'booking_template' => [
                            'Сменить шаблон можно после завершения всех будущих активных записей.',
                        ],
                    ]);
                }

                $settings['booking_template'] = $nextTemplate;
            }

            $settings['restaurant_seating_duration_minutes'] = $data['restaurant_seating_duration_minutes']
                ?? $lockedTenant->restaurantSeatingDurationMinutes();
            $settings['allow_customer_table_selection'] = $data['allow_customer_table_selection']
                ?? (bool) ($settings['allow_customer_table_selection'] ?? false);
            $lockedTenant->settings = $settings;
            $lockedTenant->allow_customer_rescheduling = $data['allow_customer_rescheduling'];
            $lockedTenant->max_customer_reschedules = $data['max_customer_reschedules'];
            $lockedTenant->booking_lead_time_minutes = $data['booking_lead_time_minutes'];
            $lockedTenant->save();
        });

        return response()->json(['data' => $this->settings($tenant->refresh())]);
    }

    /**
     * @return array{allow_customer_rescheduling: bool, allow_customer_table_selection: bool, max_customer_reschedules: ?int, booking_lead_time_minutes: int, booking_template: string, restaurant_seating_duration_minutes: int, active_upcoming_bookings_count: int}
     */
    private function settings(Tenant $tenant): array
    {
        $bookingTemplate = $tenant->settings['booking_template'] ?? BookingTemplate::ServiceFirst->value;
        if (! \is_string($bookingTemplate) || BookingTemplate::tryFrom($bookingTemplate) === null) {
            $bookingTemplate = BookingTemplate::ServiceFirst->value;
        }

        return [
            'allow_customer_rescheduling' => (bool) $tenant->allow_customer_rescheduling,
            'allow_customer_table_selection' => (bool) ($tenant->settings['allow_customer_table_selection'] ?? false),
            'max_customer_reschedules' => $tenant->max_customer_reschedules,
            'booking_lead_time_minutes' => (int) $tenant->booking_lead_time_minutes,
            'booking_template' => $bookingTemplate,
            'restaurant_seating_duration_minutes' => $tenant->restaurantSeatingDurationMinutes(),
            'active_upcoming_bookings_count' => $tenant->bookings()
                ->active()
                ->where('ends_at', '>', now())
                ->count(),
        ];
    }
}
