<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Mail\ResetAccountPassword;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\TenantFixtures;

uses(DatabaseMigrations::class);

function passwordResetHeaders($tenant): array
{
    return [
        'Origin' => 'http://localhost',
        'X-Tenant' => (string) $tenant->getKey(),
    ];
}

it('sends a reset link to verified customers and consumes it once', function () {
    Mail::fake();
    $tenant = TenantFixtures::createTenant('password-reset-customer');
    $user = TenantFixtures::createMember(
        $tenant,
        ['email' => 'customer-reset@example.test'],
        Role::Customer,
    );
    $headers = passwordResetHeaders($tenant);

    $this->withHeaders($headers)->postJson('/api/v1/auth/password/forgot', [
        'email' => $user->email,
        'account_type' => 'customer',
    ])->assertOk();

    $message = Mail::sent(ResetAccountPassword::class)->first();
    expect($message)->not->toBeNull();
    parse_str((string) parse_url($message->resetUrl, PHP_URL_QUERY), $query);

    $this->withHeaders($headers)->postJson('/api/v1/auth/password/reset', [
        'challenge_id' => $query['challenge'],
        'token' => $query['token'],
        'account_type' => 'customer',
        'password' => 'new-customer-password',
        'password_confirmation' => 'new-customer-password',
    ])->assertOk();

    expect(Hash::check('new-customer-password', $user->fresh()->password))->toBeTrue();

    $this->withHeaders($headers)->postJson('/api/v1/auth/password/reset', [
        'challenge_id' => $query['challenge'],
        'token' => $query['token'],
        'account_type' => 'customer',
        'password' => 'another-customer-password',
        'password_confirmation' => 'another-customer-password',
    ])->assertUnprocessable();
});

it('requires a valid Turnstile token after repeated password-reset requests', function () {
    Mail::fake();
    config([
        'services.turnstile.site_key' => 'test-site-key',
        'services.turnstile.secret_key' => 'test-secret-key',
    ]);
    $ip = '192.0.2.42';
    RateLimiter::clear('adaptive-captcha:password-reset:'.hash('sha256', $ip));
    $tenant = TenantFixtures::createTenant('captcha-password-reset');
    $user = TenantFixtures::createMember(
        $tenant,
        ['email' => 'captcha-reset@example.test'],
        Role::Customer,
    );
    $headers = passwordResetHeaders($tenant);

    for ($attempt = 0; $attempt < 3; $attempt++) {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withHeaders($headers)
            ->postJson('/api/v1/auth/password/forgot', [
                'email' => $user->email,
                'account_type' => 'customer',
            ])
            ->assertOk();
    }

    $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->withHeaders($headers)
        ->postJson('/api/v1/auth/password/forgot', [
            'email' => $user->email,
            'account_type' => 'customer',
        ])
        ->assertStatus(428)
        ->assertJsonPath('error', 'captcha_required')
        ->assertJsonPath('captcha.site_key', 'test-site-key');

    Http::fake([
        'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => true]),
    ]);

    $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->withHeaders($headers)
        ->postJson('/api/v1/auth/password/forgot', [
            'email' => $user->email,
            'account_type' => 'customer',
            'captcha_token' => 'valid-turnstile-token',
        ])
        ->assertOk();

    Http::assertSent(fn ($request): bool => $request['secret'] === 'test-secret-key'
    && $request['response'] === 'valid-turnstile-token'
    && $request['remoteip'] === $ip);
});

it('allows organization owners but does not send reset links to managers', function () {
    Mail::fake();
    $tenant = TenantFixtures::createTenant('password-reset-roles');
    $owner = TenantFixtures::createMember(
        $tenant,
        ['email' => 'owner-reset@example.test'],
        Role::Owner,
    );
    $manager = TenantFixtures::createMember(
        $tenant,
        ['email' => 'manager-reset@example.test'],
        Role::Manager,
    );
    $headers = passwordResetHeaders($tenant);

    foreach ([$owner->email, $manager->email] as $email) {
        $this->withHeaders($headers)->postJson('/api/v1/auth/password/forgot', [
            'email' => $email,
            'account_type' => 'organization',
        ])->assertOk();
    }

    expect(Mail::sent(ResetAccountPassword::class))->toHaveCount(1)
        ->and(DB::table('password_reset_challenges')
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $owner->getKey())
            ->exists())->toBeTrue()
        ->and(DB::table('password_reset_challenges')
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $manager->getKey())
            ->exists())->toBeFalse();
});

it('rejects reset requests for unverified accounts without sending email', function () {
    Mail::fake();
    $tenant = TenantFixtures::createTenant('password-reset-unverified');
    $user = TenantFixtures::createMember(
        $tenant,
        [
            'email' => 'unverified-reset@example.test',
            'email_verified_at' => null,
            'email_verification_pending' => true,
        ],
        Role::Customer,
    );

    $this->withHeaders(passwordResetHeaders($tenant))
        ->postJson('/api/v1/auth/password/forgot', [
            'email' => $user->email,
            'account_type' => 'customer',
        ])
        ->assertOk();

    Mail::assertNothingSent();
});

it('does not allow a reset challenge to be used in a different tenant', function () {
    Mail::fake();
    $tenant = TenantFixtures::createTenant('password-reset-source');
    $otherTenant = TenantFixtures::createTenant('password-reset-other');
    $user = TenantFixtures::createMember(
        $tenant,
        ['email' => 'tenant-reset@example.test'],
        Role::Customer,
    );

    $this->withHeaders(passwordResetHeaders($tenant))->postJson('/api/v1/auth/password/forgot', [
        'email' => $user->email,
        'account_type' => 'customer',
    ])->assertOk();
    $message = Mail::sent(ResetAccountPassword::class)->first();
    parse_str((string) parse_url($message->resetUrl, PHP_URL_QUERY), $query);

    $this->withHeaders(passwordResetHeaders($otherTenant))
        ->postJson('/api/v1/auth/password/reset', [
            'challenge_id' => $query['challenge'],
            'token' => $query['token'],
            'account_type' => 'customer',
            'password' => 'new-customer-password',
            'password_confirmation' => 'new-customer-password',
        ])
        ->assertUnprocessable();

    expect(Hash::check('test-password', $user->fresh()->password))->toBeTrue();
});
