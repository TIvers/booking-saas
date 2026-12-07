<?php

declare(strict_types=1);

use App\Enums\BookingStatus;
use App\Models\Resource;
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
 *     customer: User,
 *     resource: resource,
 *     starts_at: CarbonImmutable
 * }
 */
function resourceBookingFixtures(int $depositCents = 0): array
{
    $fixtures = BookingFixtures::bookable();
    $tenant = $fixtures['tenant'];
    $tenant->settings = ['booking_template' => 'resource_first'];
    $tenant->booking_lead_time_minutes = 0;
    $tenant->save();
    TenantFixtures::activate($tenant->refresh());

    $resource = Resource::query()->create([
        'location_id' => $fixtures['staff']->location_id,
        'name' => 'Studio room',
        'description' => 'Soundproof room',
        'hourly_rate_cents' => 12000,
        'deposit_cents' => $depositCents,
        'is_active' => true,
    ]);

    return [
        'headers' => ['X-Tenant' => (string) $tenant->getKey()],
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
