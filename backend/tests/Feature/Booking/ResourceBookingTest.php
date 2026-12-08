<?php

declare(strict_types=1);

use App\Enums\BookingStatus;
use App\Models\Resource;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\TenantFixtures;

uses(RefreshDatabase::class);

/**
 * @return array{
 *     headers: array<string, string>,
 *     tenant: Tenant,
 *     customer: User,
 *     resource: resource,
 *     starts_at: CarbonImmutable
 * }
 */
function resourceBookingFixtures(int $depositCents = 0, ?int $capacity = null): array
{
    $fixtures = BookingFixtures::bookable();
    $tenant = $fixtures['tenant'];
    $tenant->settings = ['booking_template' => 'resource_first'];
    $tenant->save();
    TenantFixtures::activate($tenant->refresh());

    $resource = Resource::query()->create([
        'location_id' => $fixtures['staff']->location_id,
        'name' => 'Studio room',
        'description' => 'Soundproof room',
        'hourly_rate_cents' => 12000,
        'deposit_cents' => $depositCents,
        'capacity' => $capacity,
        'is_active' => true,
    ]);

    return [
        'headers' => ['X-Tenant' => (string) $tenant->getKey()],
        'tenant' => $tenant,
        'customer' => $fixtures['customer'],
        'resource' => $resource,
        'starts_at' => $fixtures['starts_at'],
    ];
}

it('provides half-hour durations and creates a resource booking with a price snapshot', function () {
    Queue::fake();
    $fixtures = resourceBookingFixtures();
    $date = $fixtures['starts_at']->format('Y-m-d');
    $baseUrl = '/api/v1/resources/'.$fixtures['resource']->getKey().'/availability';

    $this->getJson($baseUrl.'?'.http_build_query(['date' => $date]), $fixtures['headers'])
        ->assertOk()
        ->assertJsonPath('data.duration_options.0', 30)
        ->assertJsonPath('data.duration_options.1', 60);

    $this->getJson(
        $baseUrl.'?'.http_build_query(['date' => $date, 'duration_min' => 60]),
        $fixtures['headers'],
    )
        ->assertOk()
        ->assertJsonPath('data.slots.0.starts_at', $fixtures['starts_at']->toIso8601String());

    $response = $this->actingAs($fixtures['customer'])
        ->withHeaders($fixtures['headers'])
        ->postJson('/api/v1/bookings', [
            'resource_id' => $fixtures['resource']->getKey(),
            'duration_min' => 60,
            'starts_at' => $fixtures['starts_at']->toIso8601String(),
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.status', BookingStatus::Confirmed->value)
        ->assertJsonPath('data.resource_id', $fixtures['resource']->getKey())
        ->assertJsonPath('data.staff_id', null)
        ->assertJsonPath('data.service_id', null)
        ->assertJsonPath('data.price_cents', 12000)
        ->assertJsonPath('data.deposit_cents', 0);
});

it('reserves the resource exclusively and uses the configured deposit', function () {
    Queue::fake();
    $fixtures = resourceBookingFixtures(depositCents: 3000);
    $payload = [
        'resource_id' => $fixtures['resource']->getKey(),
        'duration_min' => 30,
        'starts_at' => $fixtures['starts_at']->toIso8601String(),
    ];

    $first = $this->actingAs($fixtures['customer'])
        ->withHeaders($fixtures['headers'])
        ->postJson('/api/v1/bookings', $payload)
        ->assertCreated()
        ->assertJsonPath('data.status', BookingStatus::Pending->value)
        ->assertJsonPath('data.price_cents', 6000)
        ->assertJsonPath('data.deposit_cents', 3000);

    $this->actingAs($fixtures['customer'])
        ->withHeaders($fixtures['headers'])
        ->postJson('/api/v1/bookings', $payload)
        ->assertStatus(409)
        ->assertJsonPath('error', 'slot_already_taken');

    config()->set('payments.demo_enabled', true);
    $this->actingAs($fixtures['customer'])
        ->withHeaders($fixtures['headers'])
        ->postJson('/api/v1/bookings/'.$first->json('data.id').'/demo-payment')
        ->assertOk()
        ->assertJsonPath('data.amount_cents', 3000);

    expect($first->json('data.resource_id'))->toBe($fixtures['resource']->getKey());
});

it('matches restaurant parties to the smallest available table and records the guest count', function () {
    Queue::fake();
    $fixtures = resourceBookingFixtures(capacity: 4);
    $tenant = $fixtures['tenant'];
    $tenant->settings = [
        'booking_template' => 'restaurant',
        'restaurant_seating_duration_minutes' => 120,
    ];
    $tenant->save();
    TenantFixtures::activate($tenant->refresh());
    $locationId = $fixtures['resource']->location_id;
    $smallerTable = Resource::query()->create([
        'location_id' => $locationId,
        'name' => 'Table for three',
        'hourly_rate_cents' => 12000,
        'deposit_cents' => 5000,
        'capacity' => 3,
        'is_active' => true,
    ]);

    $availability = $this->getJson('/api/v1/restaurant/availability?'.http_build_query([
        'location_id' => $locationId,
        'guest_count' => 2,
        'date' => $fixtures['starts_at']->format('Y-m-d'),
    ]), $fixtures['headers'])
        ->assertOk()
        ->assertJsonPath('data.duration_min', 120)
        ->assertJsonStructure(['data' => ['slots' => [['starts_at', 'ends_at']]]]);
    $this->assertNotEmpty($availability->json('data.slots'));
    $startsAt = $availability->json('data.slots.0.starts_at');
    $payload = [
        'location_id' => $locationId,
        'guest_count' => 2,
        'starts_at' => $startsAt,
    ];

    $firstBooking = $this->actingAs($fixtures['customer'])
        ->withHeaders($fixtures['headers'])
        ->postJson('/api/v1/bookings', $payload)
        ->assertCreated()
        ->assertJsonPath('data.resource_id', $smallerTable->getKey())
        ->assertJsonPath('data.guest_count', 2)
        ->assertJsonPath('data.price_cents', 0)
        ->assertJsonPath('data.deposit_cents', 0);

    $secondBooking = $this->actingAs($fixtures['customer'])
        ->withHeaders($fixtures['headers'])
        ->postJson('/api/v1/bookings', $payload)
        ->assertCreated()
        ->assertJsonPath('data.resource_id', $fixtures['resource']->getKey())
        ->assertJsonPath('data.guest_count', 2);

    $this->actingAs($fixtures['customer'])
        ->withHeaders($fixtures['headers'])
        ->postJson('/api/v1/bookings', $payload)
        ->assertStatus(409)
        ->assertJsonPath('error', 'slot_already_taken');

    expect(
        CarbonImmutable::parse($firstBooking->json('data.starts_at'))
            ->diffInMinutes(CarbonImmutable::parse($firstBooking->json('data.ends_at')))
    )->toBe(120.0);
    $this->assertNotSame(
        $firstBooking->json('data.resource_id'),
        $secondBooking->json('data.resource_id'),
    );
});

it('allows customers to choose an available restaurant table when the tenant enables it', function () {
    Queue::fake();
    $fixtures = resourceBookingFixtures(capacity: 4);
    $tenant = $fixtures['tenant'];
    $tenant->settings = [
        'booking_template' => 'restaurant',
        'restaurant_seating_duration_minutes' => 120,
        'allow_customer_table_selection' => true,
    ];
    $tenant->save();
    TenantFixtures::activate($tenant->refresh());
    $this->withHeaders($fixtures['headers'])
        ->getJson('/api/v1/tenant')
        ->assertOk()
        ->assertJsonPath('data.allow_customer_table_selection', true);
    TenantFixtures::activate($tenant->refresh());
    $selectedTable = Resource::query()->create([
        'location_id' => $fixtures['resource']->location_id,
        'name' => 'Window table',
        'hourly_rate_cents' => 0,
        'deposit_cents' => 0,
        'capacity' => 6,
        'table_shape' => 'round',
        'layout_column' => 1,
        'layout_row' => 0,
        'is_active' => true,
    ]);
    $query = [
        'location_id' => $fixtures['resource']->location_id,
        'guest_count' => 2,
        'date' => $fixtures['starts_at']->format('Y-m-d'),
    ];
    $baseUrl = '/api/v1/restaurant/availability?'.http_build_query($query);

    $this->getJson($baseUrl, $fixtures['headers'])
        ->assertOk()
        ->assertJsonPath('data.allow_table_selection', true)
        ->assertJsonPath('data.tables.1.id', $selectedTable->getKey())
        ->assertJsonPath('data.tables.1.is_suitable_for_party', true)
        ->assertJsonPath('data.tables.1.photo_url', null)
        ->assertJsonPath('data.tables.1.is_available', true);

    $this->getJson($baseUrl.'&resource_id='.$selectedTable->getKey(), $fixtures['headers'])
        ->assertOk()
        ->assertJsonPath('data.tables.1.id', $selectedTable->getKey())
        ->assertJsonPath('data.slots.0.starts_at', $fixtures['starts_at']->toIso8601String());

    $payload = [
        'location_id' => $query['location_id'],
        'guest_count' => $query['guest_count'],
        'resource_id' => $selectedTable->getKey(),
        'starts_at' => $fixtures['starts_at']->toIso8601String(),
    ];
    $this->actingAs($fixtures['customer'])
        ->withHeaders($fixtures['headers'])
        ->postJson('/api/v1/bookings', $payload)
        ->assertCreated()
        ->assertJsonPath('data.resource_id', $selectedTable->getKey())
        ->assertJsonPath('data.guest_count', 2);

    $this->actingAs($fixtures['customer'])
        ->withHeaders($fixtures['headers'])
        ->postJson('/api/v1/bookings', $payload)
        ->assertStatus(409)
        ->assertJsonPath('error', 'slot_already_taken');
});

it('rejects customer table selection unless enabled and rejects tables below the party size', function () {
    Queue::fake();
    $fixtures = resourceBookingFixtures(capacity: 4);
    $tenant = $fixtures['tenant'];
    $tenant->settings = ['booking_template' => 'restaurant'];
    $tenant->save();
    TenantFixtures::activate($tenant->refresh());
    $basePayload = [
        'location_id' => $fixtures['resource']->location_id,
        'guest_count' => 2,
        'starts_at' => $fixtures['starts_at']->toIso8601String(),
    ];

    $this->actingAs($fixtures['customer'])
        ->withHeaders($fixtures['headers'])
        ->postJson('/api/v1/bookings', [
            ...$basePayload,
            'resource_id' => $fixtures['resource']->getKey(),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('resource_id');

    $settings = $tenant->settings;
    $settings['allow_customer_table_selection'] = true;
    $tenant->settings = $settings;
    $tenant->save();
    TenantFixtures::activate($tenant->refresh());
    $tooSmallTable = Resource::query()->create([
        'location_id' => $fixtures['resource']->location_id,
        'name' => 'One-seat table',
        'hourly_rate_cents' => 0,
        'deposit_cents' => 0,
        'capacity' => 1,
        'is_active' => true,
    ]);
    $this->getJson('/api/v1/restaurant/availability?'.http_build_query([
        'location_id' => $fixtures['resource']->location_id,
        'guest_count' => 2,
        'date' => $fixtures['starts_at']->format('Y-m-d'),
    ]), $fixtures['headers'])
        ->assertOk()
        ->assertJsonPath('data.tables.0.id', $tooSmallTable->getKey())
        ->assertJsonPath('data.tables.0.is_suitable_for_party', false)
        ->assertJsonPath('data.tables.0.is_available', false);

    $this->actingAs($fixtures['customer'])
        ->withHeaders($fixtures['headers'])
        ->postJson('/api/v1/bookings', [
            ...$basePayload,
            'resource_id' => $tooSmallTable->getKey(),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('resource_id');
});

it('rejects restaurant parties larger than every table in the selected location', function () {
    Queue::fake();
    $fixtures = resourceBookingFixtures(capacity: 4);
    $tenant = $fixtures['tenant'];
    $tenant->settings = ['booking_template' => 'restaurant'];
    $tenant->save();
    TenantFixtures::activate($tenant->refresh());
    $locationId = $fixtures['resource']->location_id;

    $this->getJson('/api/v1/restaurant/availability?'.http_build_query([
        'location_id' => $locationId,
        'guest_count' => 5,
        'date' => $fixtures['starts_at']->format('Y-m-d'),
    ]), $fixtures['headers'])
        ->assertOk()
        ->assertJsonPath('data.allow_table_selection', false)
        ->assertJsonPath('data.tables', [])
        ->assertJsonPath('data.slots', []);

    $this->actingAs($fixtures['customer'])
        ->withHeaders($fixtures['headers'])
        ->postJson('/api/v1/bookings', [
            'location_id' => $locationId,
            'guest_count' => 5,
            'starts_at' => $fixtures['starts_at']->toIso8601String(),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('guest_count');
});
