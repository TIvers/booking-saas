<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Mail\VerifyAccountEmail;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Mail;

uses(DatabaseMigrations::class);

it('creates a tenant and owner account that can access the new tenant by slug', function () {
    Mail::fake();
    $this->withHeader('Origin', 'http://localhost');

    $registration = $this->postJson('/api/v1/onboarding', [
        'organization_name' => 'Новая студия',
        'slug' => 'new-studio',
        'timezone' => 'Europe/Moscow',
        'currency' => 'RUB',
        'booking_template' => 'specialist_first',
        'owner_name' => 'Studio Owner',
        'phone' => '+7 900 123-45-67',
        'username' => 'studio-owner',
        'email' => 'owner@example.test',
        'password' => 'demo-owner-password',
        'password_confirmation' => 'demo-owner-password',
        'verification_channel' => 'code',
    ])
        ->assertAccepted()
        ->assertJsonPath('data.tenant.slug', 'new-studio')
        ->assertJsonPath('data.status', 'verification_required');

    $message = Mail::sent(VerifyAccountEmail::class)->first();
    expect($message)->not->toBeNull();

    $this->withHeaders([
        'Origin' => 'http://localhost',
        'X-Tenant-Slug' => 'new-studio',
    ])
        ->postJson('/api/v1/auth/email/verification/code', [
            'challenge_id' => $registration->json('data.verification.challenge_id'),
            'code' => $message->code,
        ])
        ->assertOk()
        ->assertJsonPath('data.user.account_type', 'organization')
        ->assertJsonPath('data.role', Role::Owner->value);

    $this->withHeader('X-Tenant-Slug', 'new-studio')
        ->getJson('/api/v1/tenant')
        ->assertOk()
        ->assertJsonPath('data.name', 'Новая студия')
        ->assertJsonPath('data.icon_url', null)
        ->assertJsonPath('data.slogan', null)
        ->assertJsonPath('data.booking_template', 'specialist_first')
        ->assertJsonPath('data.currency', 'RUB');

    $this->withHeader('X-Tenant-Slug', 'new-studio')
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.role', Role::Owner->value);
});

it('rejects duplicate tenant slugs during business onboarding', function () {
    Mail::fake();
    $this->withHeader('Origin', 'http://localhost');

    $payload = [
        'organization_name' => 'Первая студия',
        'slug' => 'same-studio',
        'timezone' => 'Europe/Moscow',
        'currency' => 'RUB',
        'owner_name' => 'First Owner',
        'phone' => '+7 900 123-45-67',
        'username' => 'first-owner',
        'email' => 'first-owner@example.test',
        'password' => 'demo-owner-password',
        'password_confirmation' => 'demo-owner-password',
        'verification_channel' => 'link',
    ];

    $this->postJson('/api/v1/onboarding', $payload)
        ->assertAccepted();

    $this->getJson('/api/v1/onboarding/slug-suggestions?name=Same%20Studio')
        ->assertOk()
        ->assertJsonPath('data.slug', 'same-studio')
        ->assertJsonPath('data.available', false)
        ->assertJsonCount(3, 'data.suggestions')
        ->assertJsonPath('data.suggestions.0', 'same-studio-online')
        ->assertJsonPath('data.suggestions.1', 'same-studio-booking')
        ->assertJsonPath('data.suggestions.2', 'same-studio-studio');

    $payload['organization_name'] = 'Вторая студия';
    $payload['email'] = 'second-owner@example.test';

    $this->postJson('/api/v1/onboarding', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('slug');

    $payload['slug'] = 'same-studio-online';
    $this->postJson('/api/v1/onboarding', $payload)
        ->assertAccepted()
        ->assertJsonPath('data.tenant.slug', 'same-studio-online');
});

it('rejects malformed email addresses during business onboarding', function () {
    $this->withHeader('Origin', 'http://localhost')
        ->postJson('/api/v1/onboarding', [
            'organization_name' => 'Email Test Studio',
            'slug' => 'email-test-studio',
            'timezone' => 'Europe/Moscow',
            'currency' => 'RUB',
            'owner_name' => 'Studio Owner',
            'phone' => '+7 (900) 123-45-67',
            'username' => 'email-test-owner',
            'email' => 'not-an-email',
            'password' => 'demo-owner-password',
            'password_confirmation' => 'demo-owner-password',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
});

it('returns not found for an unknown tenant slug', function () {
    $this->withHeader('X-Tenant-Slug', 'unknown-studio')
        ->getJson('/api/v1/tenant')
        ->assertNotFound();
});
