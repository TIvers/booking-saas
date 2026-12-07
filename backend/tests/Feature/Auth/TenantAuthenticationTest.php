<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Mail\VerifyAccountEmail;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\TenantFixtures;

uses(DatabaseMigrations::class);

it('registers a customer inside the selected tenant', function () {
    Mail::fake();
    $tenant = TenantFixtures::createTenant('registration-tenant');

    $response = $this->withHeaders([
        'Origin' => 'http://localhost',
        'X-Tenant' => (string) $tenant->getKey(),
    ])->postJson('/api/v1/auth/register', [
        'name' => 'Test Customer',
        'username' => 'test-customer',
        'email' => 'customer@example.test',
        'password' => 'correct-horse-battery',
        'password_confirmation' => 'correct-horse-battery',
        'verification_channel' => 'code',
    ]);

    $response->assertAccepted()
        ->assertJsonPath('data.status', 'verification_required')
        ->assertJsonPath('data.verification.email', 'customer@example.test');

    $message = Mail::sent(VerifyAccountEmail::class)->first();
    expect($message)->not->toBeNull();

    $headers = [
        'Origin' => 'http://localhost',
        'X-Tenant' => (string) $tenant->getKey(),
    ];
    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/email/verification/code', [
            'challenge_id' => $response->json('data.verification.challenge_id'),
            'code' => $message->code,
        ])
        ->assertOk()
        ->assertJsonPath('data.user.email', 'customer@example.test')
        ->assertJsonPath('data.user.username', 'test-customer')
        ->assertJsonPath('data.user.email_verified', true)
        ->assertJsonPath('data.user.has_password', true)
        ->assertJsonPath('data.role', 'customer');
});

it('requires email, global username, and password for local registration', function () {
    $tenant = TenantFixtures::createTenant('credentials-required-tenant');
    $headers = [
        'Origin' => 'http://localhost',
        'X-Tenant' => (string) $tenant->getKey(),
    ];

    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/register', [
            'name' => 'Incomplete Customer',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['username', 'email']);
});

it('returns a fresh email verification challenge when an unverified registrant signs in', function () {
    Mail::fake();
    $tenant = TenantFixtures::createTenant('identifier-required-tenant');
    $headers = [
        'Origin' => 'http://localhost',
        'X-Tenant' => (string) $tenant->getKey(),
    ];

    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/register', [
            'name' => 'Unverified Customer',
            'username' => 'unverified-customer',
            'email' => 'unverified@example.test',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
            'verification_channel' => 'code',
        ])
        ->assertAccepted();

    $response = $this->withHeaders($headers)
        ->postJson('/api/v1/auth/login', [
            'login' => 'unverified-customer',
            'password' => 'correct-horse-battery',
            'verification_channel' => 'code',
        ])
        ->assertAccepted()
        ->assertJsonPath('data.status', 'verification_required');

    expect(Mail::sent(VerifyAccountEmail::class))->toHaveCount(2)
        ->and($response->json('data.verification.channel'))->toBe('code');
});

it('verifies a desktop registration using the emailed link', function () {
    Mail::fake();
    $tenant = TenantFixtures::createTenant('link-registration-tenant');
    $headers = [
        'Origin' => 'http://localhost',
        'X-Tenant' => (string) $tenant->getKey(),
    ];

    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/register', [
            'name' => 'Link Customer',
            'username' => 'link-customer',
            'email' => 'link-customer@example.test',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
            'verification_channel' => 'link',
        ])
        ->assertAccepted();

    $message = Mail::sent(VerifyAccountEmail::class)->first();
    expect($message)->not->toBeNull();
    parse_str((string) parse_url($message->verificationUrl, PHP_URL_QUERY), $query);

    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/email/verification/link', [
            'challenge_id' => $query['challenge'] ?? null,
            'token' => $query['token'] ?? null,
        ])
        ->assertOk()
        ->assertJsonPath('data.user.email_verified', true)
        ->assertJsonPath('data.user.username', 'link-customer');
});

it('authenticates a tenant member and returns the selected tenant context', function () {
    $tenant = TenantFixtures::createTenant('login-tenant');
    $user = TenantFixtures::createMember($tenant, [
        'email' => 'owner@example.test',
        'password' => 'correct-horse-battery',
    ]);

    $headers = [
        'Origin' => 'http://localhost',
        'X-Tenant' => (string) $tenant->getKey(),
    ];

    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/organization/login', [
            'login' => 'owner@example.test',
            'password' => 'correct-horse-battery',
        ])
        ->assertOk()
        ->assertJsonPath('data.user.id', $user->getKey())
        ->assertJsonPath('data.user.account_type', 'organization')
        ->assertJsonPath('data.role', 'owner');
});

it('requires a fresh Turnstile token for each login after repeated failures', function () {
    config([
        'services.turnstile.site_key' => 'test-site-key',
        'services.turnstile.secret_key' => 'test-secret-key',
    ]);
    $ip = '192.0.2.41';
    RateLimiter::clear('adaptive-captcha:login:'.hash('sha256', $ip));
    $tenant = TenantFixtures::createTenant('captcha-login-tenant');
    TenantFixtures::createMember($tenant, [
        'email' => 'captcha-owner@example.test',
        'password' => 'correct-horse-battery',
    ]);
    $headers = [
        'Origin' => 'http://localhost',
        'X-Tenant' => (string) $tenant->getKey(),
    ];

    for ($attempt = 0; $attempt < 3; $attempt++) {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withHeaders($headers)
            ->postJson('/api/v1/auth/organization/login', [
                'login' => 'captcha-owner@example.test',
                'password' => 'wrong-password',
            ])
            ->assertUnprocessable();
    }

    $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->withHeaders($headers)
        ->postJson('/api/v1/auth/organization/login', [
            'login' => 'captcha-owner@example.test',
            'password' => 'correct-horse-battery',
        ])
        ->assertStatus(428)
        ->assertJsonPath('error', 'captcha_required')
        ->assertJsonPath('captcha.site_key', 'test-site-key');

    Http::fakeSequence('https://challenges.cloudflare.com/turnstile/v0/siteverify')
        ->push(['success' => true])
        ->push(['success' => true]);

    $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->withHeaders($headers)
        ->postJson('/api/v1/auth/organization/login', [
            'login' => 'captcha-owner@example.test',
            'password' => 'wrong-password',
            'captcha_token' => 'first-turnstile-token',
        ])
        ->assertUnprocessable();

    Http::assertSent(fn ($request): bool => $request['secret'] === 'test-secret-key'
        && $request['response'] === 'first-turnstile-token'
        && $request['remoteip'] === $ip);

    $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->withHeaders($headers)
        ->postJson('/api/v1/auth/organization/login', [
            'login' => 'captcha-owner@example.test',
            'password' => 'correct-horse-battery',
        ])
        ->assertStatus(428)
        ->assertJsonPath('error', 'captcha_required');

    $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->withHeaders($headers)
        ->postJson('/api/v1/auth/organization/login', [
            'login' => 'captcha-owner@example.test',
            'password' => 'correct-horse-battery',
            'captcha_token' => 'second-turnstile-token',
        ])
        ->assertOk()
        ->assertJsonPath('data.role', 'owner');

    Http::assertSent(fn ($request): bool => $request['secret'] === 'test-secret-key'
        && $request['response'] === 'second-turnstile-token'
        && $request['remoteip'] === $ip);
});

it('persists whether the organization interface follows the page theme', function () {
    $tenant = TenantFixtures::createTenant('interface-preferences-tenant');
    $owner = TenantFixtures::createMember($tenant, [
        'email' => 'interface-owner@example.test',
    ]);
    $headers = [
        'Origin' => 'http://localhost',
        'X-Tenant' => (string) $tenant->getKey(),
    ];
    $session = [Auth::guard('web')->getName() => $owner->getAuthIdentifier()];

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->withSession($session)
        ->putJson('/api/v1/auth/preferences', [
            'adapt_interface_to_organization' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.adapt_interface_to_organization', true)
        ->assertJsonPath('data.use_organization_theme', true);

    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.user.adapt_interface_to_organization', true);
});

it('sends an email verification challenge before allowing an unverified organization account to sign in', function () {
    Mail::fake();
    $tenant = TenantFixtures::createTenant('unverified-organization-login-tenant');
    $owner = TenantFixtures::createMember($tenant, [
        'email' => 'unverified-owner@example.test',
        'email_verified_at' => null,
        'email_verification_pending' => false,
        'password' => 'correct-horse-battery',
    ]);
    $headers = [
        'Origin' => 'http://localhost',
        'X-Tenant' => (string) $tenant->getKey(),
    ];

    $response = $this->withHeaders($headers)
        ->postJson('/api/v1/auth/organization/login', [
            'login' => 'unverified-owner@example.test',
            'password' => 'correct-horse-battery',
            'verification_channel' => 'code',
        ])
        ->assertAccepted()
        ->assertJsonPath('data.status', 'verification_required')
        ->assertJsonPath('data.verification.email', 'unverified-owner@example.test');

    $message = Mail::sent(VerifyAccountEmail::class)->first();
    expect($message)->not->toBeNull();

    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/email/verification/code', [
            'challenge_id' => $response->json('data.verification.challenge_id'),
            'code' => $message->code,
        ])
        ->assertOk()
        ->assertJsonPath('data.user.id', $owner->getKey())
        ->assertJsonPath('data.user.email_verified', true)
        ->assertJsonPath('data.role', 'owner');
});

it('allows a tenant member to sign in with either username or email', function () {
    $tenant = TenantFixtures::createTenant('legacy-login-tenant');
    $customer = TenantFixtures::createMember($tenant, [
        'email' => 'legacy-customer@example.test',
        'password' => 'correct-horse-battery',
    ], Role::Customer);
    $headers = [
        'Origin' => 'http://localhost',
        'X-Tenant' => (string) $tenant->getKey(),
    ];

    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/login', [
            'login' => 'legacy-customer@example.test',
            'password' => 'correct-horse-battery',
        ])
        ->assertOk()
        ->assertJsonPath('data.user.id', $customer->getKey())
        ->assertJsonPath('data.user.username', null);

    $this->withHeaders($headers)
        ->putJson('/api/v1/auth/username', ['username' => 'legacy-client'])
        ->assertOk()
        ->assertJsonPath('data.username', 'legacy-client');

    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/login', [
            'login' => 'LEGACY-CUSTOMER@EXAMPLE.TEST',
            'password' => 'correct-horse-battery',
        ])
        ->assertOk()
        ->assertJsonPath('data.user.id', $customer->getKey());

    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/login', [
            'login' => 'legacy-client',
            'password' => 'correct-horse-battery',
        ])
        ->assertOk()
        ->assertJsonPath('data.user.id', $customer->getKey());
});

it('allows identical email and username across customer and organization accounts', function () {
    $tenant = TenantFixtures::createTenant('split-account-login-tenant');
    $customer = TenantFixtures::createMember($tenant, [
        'email' => 'shared@example.test',
        'username' => 'shared-login',
        'password' => 'customer-password',
    ], Role::Customer);
    $organization = TenantFixtures::createMember($tenant, [
        'email' => 'shared@example.test',
        'username' => 'shared-login',
        'password' => 'organization-password',
    ], Role::Owner);
    $headers = [
        'Origin' => 'http://localhost',
        'X-Tenant' => (string) $tenant->getKey(),
    ];

    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/login', [
            'login' => 'shared@example.test',
            'password' => 'customer-password',
        ])
        ->assertOk()
        ->assertJsonPath('data.user.id', $customer->getKey())
        ->assertJsonPath('data.user.account_type', 'customer')
        ->assertJsonPath('data.role', 'customer');

    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/organization/login', [
            'login' => 'shared@example.test',
            'password' => 'organization-password',
        ])
        ->assertOk()
        ->assertJsonPath('data.user.id', $organization->getKey())
        ->assertJsonPath('data.user.account_type', 'organization')
        ->assertJsonPath('data.role', 'owner');

    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/organization/login', [
            'login' => 'shared-login',
            'password' => 'organization-password',
        ])
        ->assertOk()
        ->assertJsonPath('data.user.id', $organization->getKey());

    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/login', [
            'login' => 'shared-login',
            'password' => 'organization-password',
        ])
        ->assertUnprocessable();

    $this->withHeaders($headers)
        ->postJson('/api/v1/auth/organization/login', [
            'login' => 'shared-login',
            'password' => 'customer-password',
        ])
        ->assertUnprocessable();

    TenantFixtures::activate($tenant);
    DB::table('users')->where('id', $customer->getKey())->delete();
});

it('returns the authenticated member in the selected tenant', function () {
    $tenant = TenantFixtures::createTenant('me-tenant');
    $user = TenantFixtures::createMember($tenant);

    $this->actingAs($user)
        ->withHeader('X-Tenant', (string) $tenant->getKey())
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.tenant.id', $tenant->getKey());
});

it('allows a member to update their profile name and phone number', function () {
    $tenant = TenantFixtures::createTenant('profile-tenant');
    $user = TenantFixtures::createMember($tenant);
    $headers = ['X-Tenant' => (string) $tenant->getKey()];

    $this->actingAs($user)
        ->withHeaders($headers)
        ->putJson('/api/v1/auth/profile', [
            'name' => 'Иван Иванов',
            'phone' => '+7 (900) 123-45-67',
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Иван Иванов')
        ->assertJsonPath('data.phone', '+7 (900) 123-45-67');

    $this->actingAs($user)
        ->withHeaders($headers)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.user.name', 'Иван Иванов')
        ->assertJsonPath('data.user.phone', '+7 (900) 123-45-67');
});

it('does not allow a member to use another tenant context', function () {
    $memberTenant = TenantFixtures::createTenant('member-tenant');
    $user = TenantFixtures::createMember($memberTenant);
    $otherTenant = TenantFixtures::createTenant('other-tenant');

    $this->actingAs($user)
        ->withHeader('X-Tenant', (string) $otherTenant->getKey())
        ->getJson('/api/v1/auth/me')
        ->assertForbidden();
});
