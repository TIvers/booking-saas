<?php

declare(strict_types=1);

use App\Enums\BookingStatus;
use App\Mail\VerifyAccountEmail;
use App\Models\Booking;
use App\Models\Membership;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Tests\Support\BookingFixtures;
use Tests\Support\TenantFixtures;

uses(DatabaseMigrations::class);

it('registers a customer globally without selecting an organization', function () {
    Mail::fake();

    $response = $this->withHeader('Origin', 'http://localhost')
        ->postJson('/api/v1/customer/auth/register', [
            'name' => 'Global Customer',
            'username' => 'global-customer',
            'email' => 'global-customer@example.test',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
            'verification_channel' => 'code',
        ])
        ->assertAccepted()
        ->assertJsonPath('data.status', 'verification_required')
        ->assertJsonPath('data.verification.email', 'global-customer@example.test');

    $message = Mail::sent(VerifyAccountEmail::class)->first();
    expect($message)->not->toBeNull();

    $this->withHeader('Origin', 'http://localhost')
        ->postJson('/api/v1/customer/auth/email/verification/code', [
            'challenge_id' => $response->json('data.verification.challenge_id'),
            'code' => $message->code,
        ])
        ->assertOk()
        ->assertJsonPath('data.user.account_type', 'customer')
        ->assertJsonPath('data.user.email', 'global-customer@example.test')
        ->assertJsonPath('data.user.email_verified', true);
});

it('allows a customer to sign in from the platform without a tenant context', function () {
    $fixtures = BookingFixtures::bookable();

    $this->withHeader('Origin', 'http://localhost')
        ->postJson('/api/v1/customer/auth/login', [
            'login' => $fixtures['customer']->email,
            'password' => 'test-password',
            'remember' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.user.id', $fixtures['customer']->getKey())
        ->assertJsonPath('data.user.account_type', 'customer')
        ->assertJsonPath('data.role', 'customer');
});

it('shows customer bookings across organizations and provisions each membership', function () {
    $first = BookingFixtures::bookable();
    $second = BookingFixtures::bookable();
    $customer = $first['customer'];
    $session = [Auth::guard('web')->getName() => $customer->getAuthIdentifier()];

    $this->actingAs($customer)
        ->withHeader('Origin', 'http://localhost')
        ->withSession($session)
        ->postJson('/api/v1/customer/auth/ensure-tenant', [
            'tenant_slug' => $second['tenant']->slug,
        ])
        ->assertNoContent();

    TenantFixtures::activate($first['tenant']);
    Booking::query()->create([
        'staff_id' => $first['staff']->getKey(),
        'service_id' => $first['service']->getKey(),
        'customer_id' => $customer->getKey(),
        'starts_at' => $first['starts_at'],
        'ends_at' => $first['starts_at']->addMinutes(30),
        'status' => BookingStatus::Confirmed,
    ]);

    TenantFixtures::activate($second['tenant']);
    expect(Membership::query()->where('user_id', $customer->getKey())->exists())->toBeTrue();
    Booking::query()->create([
        'staff_id' => $second['staff']->getKey(),
        'service_id' => $second['service']->getKey(),
        'customer_id' => $customer->getKey(),
        'starts_at' => $second['starts_at'],
        'ends_at' => $second['starts_at']->addMinutes(30),
        'status' => BookingStatus::Confirmed,
    ]);

    $response = $this->actingAs($customer)
        ->withHeader('Origin', 'http://localhost')
        ->withSession($session)
        ->getJson('/api/v1/customer/bookings')
        ->assertOk()
        ->assertJsonPath('meta.total', 2);

    expect(collect($response->json('data'))->pluck('organization_slug')->all())
        ->toContain($first['tenant']->slug, $second['tenant']->slug);
});
