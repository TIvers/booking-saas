<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\Staff;
use App\Models\WorkSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\Support\BookingFixtures;
use Tests\Support\TenantFixtures;

uses(DatabaseMigrations::class);

it('allows only the tenant owner to update booking policies', function () {
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];
    $settings = [
        'allow_customer_rescheduling' => false,
        'max_customer_reschedules' => 2,
        'booking_lead_time_minutes' => 1440,
        'booking_template' => 'service_first',
        'restaurant_seating_duration_minutes' => 90,
        'allow_customer_table_selection' => false,
    ];

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->putJson('/api/v1/manage/booking-settings', $settings)
        ->assertOk()
        ->assertJsonPath('data.max_customer_reschedules', 2)
        ->assertJsonPath('data.booking_lead_time_minutes', 1440)
        ->assertJsonPath('data.booking_template', 'service_first')
        ->assertJsonPath('data.restaurant_seating_duration_minutes', 90)
        ->assertJsonPath('data.allow_customer_table_selection', false);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->putJson('/api/v1/manage/booking-settings', [
            ...$settings,
            'booking_template' => 'specialist_first',
        ])
        ->assertOk()
        ->assertJsonPath('data.booking_template', 'specialist_first');

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->putJson('/api/v1/manage/booking-settings', [
            ...$settings,
            'booking_template' => 'restaurant',
            'allow_customer_table_selection' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.booking_template', 'restaurant')
        ->assertJsonPath('data.allow_customer_table_selection', true);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->putJson('/api/v1/manage/booking-settings', [
            ...$settings,
            'restaurant_seating_duration_minutes' => 95,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('restaurant_seating_duration_minutes');

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->putJson('/api/v1/manage/booking-settings', $settings)
        ->assertForbidden();
});

it('allows only customer members to create bookings', function () {
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];
    $organizationUsers = [
        $fixtures['owner'],
        TenantFixtures::createMember($fixtures['tenant'], role: Role::Manager),
        TenantFixtures::createMember($fixtures['tenant'], role: Role::Staff),
    ];
    $booking = [
        'staff_id' => $fixtures['staff']->getKey(),
        'service_id' => $fixtures['service']->getKey(),
        'starts_at' => $fixtures['starts_at']->toIso8601String(),
    ];

    foreach ($organizationUsers as $user) {
        $this->actingAs($user)
            ->withHeaders($headers)
            ->postJson('/api/v1/bookings', $booking)
            ->assertForbidden();
    }

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/bookings', $booking)
        ->assertCreated();
});

it('applies a service lead-time override instead of the tenant default', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-05 00:00:00', 'UTC'));
    $fixtures = BookingFixtures::bookable();
    $fixtures['tenant']->update(['booking_lead_time_minutes' => 83 * 60]);
    $fixtures['service']->update(['booking_lead_time_minutes' => 81 * 60]);
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];
    $query = http_build_query([
        'staff_id' => $fixtures['staff']->getKey(),
        'service_id' => $fixtures['service']->getKey(),
        'date' => $fixtures['starts_at']->format('Y-m-d'),
    ]);

    $this->getJson('/api/v1/slots?'.$query, $headers)
        ->assertOk()
        ->assertJsonPath('data.0.starts_at', $fixtures['starts_at']->toIso8601String());

    $fixtures['service']->update(['booking_lead_time_minutes' => null]);

    $this->getJson('/api/v1/slots?'.$query, $headers)
        ->assertOk()
        ->assertJsonPath(
            'data.0.starts_at',
            $fixtures['starts_at']->addHour()->toIso8601String(),
        );

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/bookings', [
            'staff_id' => $fixtures['staff']->getKey(),
            'service_id' => $fixtures['service']->getKey(),
            'starts_at' => $fixtures['starts_at']->toIso8601String(),
        ])
        ->assertStatus(409);

    $fixtures['service']->update(['booking_lead_time_minutes' => 81 * 60]);

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/bookings', [
            'staff_id' => $fixtures['staff']->getKey(),
            'service_id' => $fixtures['service']->getKey(),
            'starts_at' => $fixtures['starts_at']->toIso8601String(),
        ])
        ->assertCreated();
});

it('allows a booking with any eligible specialist at the selected location', function () {
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];
    TenantFixtures::activate($fixtures['tenant']);
    $secondStaff = Staff::query()->create([
        'location_id' => $fixtures['staff']->location_id,
        'display_name' => 'Sam',
        'is_active' => true,
    ]);
    $secondStaff->services()->attach($fixtures['service']->getKey());
    WorkSchedule::query()->create([
        'staff_id' => $secondStaff->getKey(),
        'weekday' => $fixtures['starts_at']->dayOfWeekIso,
        'start_time' => '09:00',
        'end_time' => '17:00',
    ]);

    $query = http_build_query([
        'any_staff' => 1,
        'location_id' => $fixtures['staff']->location_id,
        'service_id' => $fixtures['service']->getKey(),
        'date' => $fixtures['starts_at']->format('Y-m-d'),
    ]);

    $this->getJson('/api/v1/slots?'.$query, $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('any_staff');

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/bookings', [
            'staff_id' => $fixtures['staff']->getKey(),
            'service_id' => $fixtures['service']->getKey(),
            'starts_at' => $fixtures['starts_at']->toIso8601String(),
        ])
        ->assertCreated();

    $fixtures['tenant']->settings = ['booking_template' => 'any_available'];
    $fixtures['tenant']->save();

    $this->getJson('/api/v1/slots?'.$query, $headers)
        ->assertOk()
        ->assertJsonFragment(['starts_at' => $fixtures['starts_at']->toIso8601String()]);

    $secondCustomer = TenantFixtures::createMember(
        $fixtures['tenant'],
        role: Role::Customer,
    );
    $this->actingAs($secondCustomer)
        ->withHeaders($headers)
        ->postJson('/api/v1/bookings', [
            'staff_id' => $secondStaff->getKey(),
            'service_id' => $fixtures['service']->getKey(),
            'starts_at' => $fixtures['starts_at']->addMinutes(15)->toIso8601String(),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('any_staff');

    $this->actingAs($secondCustomer)
        ->withHeaders($headers)
        ->postJson('/api/v1/bookings', [
            'any_staff' => true,
            'location_id' => $fixtures['staff']->location_id,
            'service_id' => $fixtures['service']->getKey(),
            'starts_at' => $fixtures['starts_at']->toIso8601String(),
        ])
        ->assertCreated()
        ->assertJsonPath('data.staff_id', $secondStaff->getKey());
});

it('defers changing the booking template until active upcoming bookings finish', function () {
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/bookings', [
            'staff_id' => $fixtures['staff']->getKey(),
            'service_id' => $fixtures['service']->getKey(),
            'starts_at' => $fixtures['starts_at']->toIso8601String(),
        ])
        ->assertCreated();

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->putJson('/api/v1/manage/booking-settings', [
            'allow_customer_rescheduling' => true,
            'max_customer_reschedules' => null,
            'booking_lead_time_minutes' => 0,
            'booking_template' => 'specialist_first',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('booking_template');

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/manage/booking-settings')
        ->assertOk()
        ->assertJsonPath('data.booking_template', 'service_first')
        ->assertJsonPath('data.active_upcoming_bookings_count', 1);
});

it('enforces the customer rescheduling limit', function () {
    $fixtures = BookingFixtures::bookable();
    $fixtures['tenant']->update([
        'allow_customer_rescheduling' => false,
        'max_customer_reschedules' => 1,
    ]);
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];

    $created = $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/bookings', [
            'staff_id' => $fixtures['staff']->getKey(),
            'service_id' => $fixtures['service']->getKey(),
            'starts_at' => $fixtures['starts_at']->toIso8601String(),
        ])
        ->assertCreated();

    $bookingId = $created->json('data.id');

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson("/api/v1/bookings/{$bookingId}/reschedule", [
            'starts_at' => $fixtures['starts_at']->addMinutes(15)->toIso8601String(),
        ])
        ->assertForbidden();

    $fixtures['tenant']->update(['allow_customer_rescheduling' => true]);

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson("/api/v1/bookings/{$bookingId}/reschedule", [
            'starts_at' => $fixtures['starts_at']->addMinutes(15)->toIso8601String(),
        ])
        ->assertOk();

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson("/api/v1/bookings/{$bookingId}/reschedule", [
            'starts_at' => $fixtures['starts_at']->addMinutes(30)->toIso8601String(),
        ])
        ->assertStatus(409);
});
