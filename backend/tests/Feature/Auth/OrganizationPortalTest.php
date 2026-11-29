<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Mail\ResetAccountPassword;
use App\Models\Membership;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Support\TenantFixtures;

uses(DatabaseMigrations::class);

it('finds an organization account and returns its organization for automatic routing', function () {
    $tenant = TenantFixtures::createTenant('global-owner-login');
    $owner = TenantFixtures::createMember($tenant, [
        'email' => 'global-owner@example.test',
        'password' => 'correct-horse-battery',
    ]);

    $this->withHeader('Origin', 'http://localhost')
        ->postJson('/api/v1/organization/auth/login', [
            'login' => 'global-owner@example.test',
            'password' => 'correct-horse-battery',
        ])
        ->assertOk()
        ->assertJsonPath('data.organizations.0.slug', $tenant->slug)
        ->assertJsonPath('data.organizations.0.role', 'owner');
});

it('returns every organization an account can manage', function () {
    $firstTenant = TenantFixtures::createTenant('first-global-manager-login');
    $manager = TenantFixtures::createMember($firstTenant, [
        'email' => 'global-manager@example.test',
        'password' => 'correct-horse-battery',
    ], Role::Manager);
    $secondTenant = TenantFixtures::createTenant('second-global-manager-login');
    TenantFixtures::activate($secondTenant);
    Membership::query()->create([
        'user_id' => $manager->getKey(),
        'role' => Role::Owner,
        'username' => 'global-manager',
    ]);

    $this->withHeader('Origin', 'http://localhost')
        ->postJson('/api/v1/organization/auth/login', [
            'login' => 'global-manager',
            'password' => 'correct-horse-battery',
        ])
        ->assertOk()
        ->assertJsonCount(2, 'data.organizations')
        ->assertJsonFragment(['slug' => $firstTenant->slug, 'role' => 'manager'])
        ->assertJsonFragment(['slug' => $secondTenant->slug, 'role' => 'owner']);
});

it('sends an organization password reset without requiring organization selection', function () {
    Mail::fake();
    $tenant = TenantFixtures::createTenant('global-manager-reset');
    $manager = TenantFixtures::createMember($tenant, [
        'email' => 'global-manager-reset@example.test',
        'password' => 'correct-horse-battery',
    ], Role::Manager);

    $this->withHeader('Origin', 'http://localhost')
        ->postJson('/api/v1/organization/auth/password/forgot', [
            'email' => 'global-manager-reset@example.test',
        ])
        ->assertOk();

    $message = Mail::sent(ResetAccountPassword::class)->first();
    expect($message)->not->toBeNull();
    parse_str((string) parse_url($message->resetUrl, PHP_URL_QUERY), $query);
    expect($query)->toHaveKeys(['tenant', 'account', 'challenge', 'token']);

    $this->withHeaders([
        'Origin' => 'http://localhost',
        'X-Tenant' => (string) $tenant->getKey(),
    ])->postJson('/api/v1/auth/password/reset', [
        'challenge_id' => $query['challenge'],
        'token' => $query['token'],
        'account_type' => 'organization',
        'password' => 'new-manager-password',
        'password_confirmation' => 'new-manager-password',
    ])->assertOk();

    expect(Hash::check('new-manager-password', $manager->fresh()->password))->toBeTrue();
});
