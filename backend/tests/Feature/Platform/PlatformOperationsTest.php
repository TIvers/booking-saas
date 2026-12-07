<?php

declare(strict_types=1);

use App\Enums\BookingStatus;
use App\Enums\PlatformRole;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\PlatformUser;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\TenantFixtures;

uses(DatabaseMigrations::class);

it('creates platform operators with one-time passwords and allows superusers to regenerate them', function () {
    $superuser = PlatformUser::query()->create([
        'name' => 'Platform superuser',
        'username' => 'platform-superuser',
        'email' => 'superuser@example.test',
        'password' => 'a-strong-password',
        'role' => PlatformRole::Superuser,
    ]);

    $created = $this->actingAs($superuser, 'platform')
        ->postJson('/api/v1/platform/operators', [
            'name' => 'Support operator',
        ])
        ->assertCreated()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonMissingPath('data.user.email');
    $operatorId = (int) $created->json('data.user.id');
    $initialPassword = $created->json('data.password');

    expect(strlen($initialPassword))->toBe(32)
        ->and(Str::startsWith($created->json('data.user.username'), 'support-'))->toBeTrue();

    $operator = PlatformUser::query()->findOrFail($operatorId);
    expect($operator->email)->toBeNull()
        ->and(Hash::check($initialPassword, $operator->password))->toBeTrue();

    $rotated = $this->actingAs($superuser, 'platform')
        ->postJson('/api/v1/platform/operators/'.$operatorId.'/password')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private');
    $newPassword = $rotated->json('data.password');

    $operator->refresh();
    expect($newPassword)->not->toBe($initialPassword)
        ->and(Hash::check($newPassword, $operator->password))->toBeTrue()
        ->and(Hash::check($initialPassword, $operator->password))->toBeFalse();

    $this->actingAs($superuser, 'platform')
        ->getJson('/api/v1/platform/operators')
        ->assertOk()
        ->assertJsonMissingPath('data.0.password');

    $this->actingAs($operator, 'platform')
        ->getJson('/api/v1/platform/operators')
        ->assertForbidden();

    $this->actingAs($operator, 'platform')
        ->postJson('/api/v1/platform/operators/'.$operatorId.'/password')
        ->assertForbidden();
});

it('allows platform users to sign in with their internal username', function () {
    $operator = PlatformUser::query()->create([
        'name' => 'Support operator',
        'username' => 'support-user',
        'email' => null,
        'password' => 'a-strong-password',
        'role' => PlatformRole::Operator,
    ]);

    $this->withHeader('Origin', 'http://localhost')
        ->postJson('/api/v1/platform/auth/login', [
            'username' => $operator->username,
            'password' => 'a-strong-password',
        ])
        ->assertOk()
        ->assertJsonPath('data.user.username', 'support-user')
        ->assertJsonMissingPath('data.user.email');
});

it('freezes future bookings, blocks new bookings, and notifies the customer', function () {
    Queue::fake();
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];
    $bookingResponse = $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/bookings', [
            'staff_id' => $fixtures['staff']->getKey(),
            'service_id' => $fixtures['service']->getKey(),
            'starts_at' => $fixtures['starts_at']->toIso8601String(),
        ])
        ->assertCreated();

    $bookingId = (int) $bookingResponse->json('data.id');
    $platformUser = PlatformUser::query()->create([
        'name' => 'Platform admin',
        'username' => 'platform-admin',
        'email' => 'platform@example.test',
        'password' => 'a-strong-password',
        'role' => PlatformRole::Superuser,
    ]);

    $this->actingAs($platformUser, 'platform')
        ->postJson('/api/v1/platform/organizations/'.$fixtures['tenant']->getKey().'/freeze', [
            'reason' => 'Temporary administrative review.',
        ])
        ->assertOk()
        ->assertJsonPath('data.bookings_frozen', 1);

    TenantFixtures::activate($fixtures['tenant']);
    expect(Booking::query()->findOrFail($bookingId)->status)->toBe(BookingStatus::Frozen);
    expect(UserNotification::query()->where('booking_id', $bookingId)->exists())->toBeTrue();
    expect(UserNotification::query()
        ->where('user_id', $fixtures['owner']->getKey())
        ->where('message', 'like', 'Сайт организации заморожен%')
        ->exists())->toBeTrue();

    $this->getJson('/api/v1/slots', $headers)
        ->assertOk()
        ->assertExactJson(['data' => []]);

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/bookings', [
            'staff_id' => $fixtures['staff']->getKey(),
            'service_id' => $fixtures['service']->getKey(),
            'starts_at' => $fixtures['starts_at']->addMinutes(30)->toIso8601String(),
        ])
        ->assertStatus(409);

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->getJson('/api/v1/notifications')
        ->assertOk()
        ->assertJsonFragment(['message' => 'Запись №'.$bookingId.' заморожена.']);

    $this->actingAs($platformUser, 'platform')
        ->postJson('/api/v1/platform/organizations/'.$fixtures['tenant']->getKey().'/unfreeze')
        ->assertOk()
        ->assertJsonPath('data.is_frozen', false)
        ->assertJsonPath('data.already_unfrozen', false);

    TenantFixtures::activate($fixtures['tenant']);
    $unfrozenTenant = $fixtures['tenant']->fresh();
    expect($unfrozenTenant->is_frozen)->toBeFalse()
        ->and($unfrozenTenant->frozen_at)->toBeNull()
        ->and($unfrozenTenant->freeze_reason)->toBeNull()
        ->and($unfrozenTenant->frozen_by_platform_user_id)->toBeNull()
        ->and(Booking::query()->findOrFail($bookingId)->status)->toBe(BookingStatus::Frozen)
        ->and(UserNotification::query()
            ->where('user_id', $fixtures['owner']->getKey())
            ->where('message', 'Сайт организации разморожен.')
            ->count())->toBe(1);

    $availableSlots = $this->withHeaders($headers)
        ->getJson('/api/v1/slots?'.http_build_query([
            'staff_id' => $fixtures['staff']->getKey(),
            'service_id' => $fixtures['service']->getKey(),
            'date' => $fixtures['starts_at']->toDateString(),
        ]))
        ->assertOk()
        ->json('data');
    expect($availableSlots)->not->toBeEmpty();

    $this->actingAs($platformUser, 'platform')
        ->postJson('/api/v1/platform/organizations/'.$fixtures['tenant']->getKey().'/unfreeze')
        ->assertOk()
        ->assertJsonPath('data.already_unfrozen', true);
});

it('records and ends owner impersonation without dropping the platform session', function () {
    $this->withHeader('Origin', 'http://localhost');
    $fixtures = BookingFixtures::bookable();
    $platformUser = PlatformUser::query()->create([
        'name' => 'Platform operator',
        'username' => 'platform-operator',
        'email' => 'operator@example.test',
        'password' => 'a-strong-password',
        'role' => PlatformRole::Operator,
    ]);

    $this->actingAs($platformUser, 'platform')
        ->postJson('/api/v1/platform/organizations/'.$fixtures['tenant']->getKey().'/impersonate')
        ->assertOk()
        ->assertJsonPath('data.tenant_slug', $fixtures['tenant']->slug);

    $this->withHeader('X-Tenant', (string) $fixtures['tenant']->getKey())
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.role', Role::Owner->value);

    $this->postJson('/api/v1/platform/impersonate/stop')
        ->assertOk()
        ->assertJsonPath('data.impersonating', false);

    $this->withHeader('X-Tenant', (string) $fixtures['tenant']->getKey())
        ->getJson('/api/v1/auth/me')
        ->assertUnauthorized();
});

it('keeps tenant support conversations private to their requester and tenant', function () {
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];
    $ownerTicket = $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->postJson('/api/v1/support/tickets', [
            'topic' => 'organization',
            'subject' => 'Вопрос владельца',
            'message' => 'Пожалуйста, помогите с настройкой организации.',
        ])
        ->assertCreated()
        ->json('data');

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/support/tickets/'.$ownerTicket['id'])
        ->assertOk()
        ->assertJsonPath('data.messages.0.body', 'Пожалуйста, помогите с настройкой организации.');

    $created = $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/support/tickets', [
            'topic' => 'booking',
            'subject' => 'Вопрос по моей записи',
            'message' => 'Пожалуйста, уточните детали записи.',
        ])
        ->assertCreated();
    $ticketId = (int) $created->json('data.id');

    $otherCustomer = TenantFixtures::createMember($fixtures['tenant'], role: Role::Customer);
    $this->actingAs($otherCustomer)
        ->withHeaders($headers)
        ->getJson('/api/v1/support/tickets/'.$ticketId)
        ->assertNotFound();

    $otherTenant = TenantFixtures::createTenant('other-'.Str::lower(Str::random(8)));
    $otherTenantCustomer = TenantFixtures::createMember($otherTenant, role: Role::Customer);
    $this->actingAs($otherTenantCustomer)
        ->withHeader('X-Tenant', (string) $otherTenant->getKey())
        ->getJson('/api/v1/support/tickets/'.$ticketId)
        ->assertNotFound();
});

it('allows authorized organization members to view private support image attachments', function () {
    Storage::fake('local');
    $fixtures = BookingFixtures::bookable();
    $headers = [
        'X-Tenant' => (string) $fixtures['tenant']->getKey(),
        'Accept' => 'application/json',
    ];
    $image = UploadedFile::fake()->createWithContent(
        'evidence.png',
        (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/rWQAAAAASUVORK5CYII=',
        ),
    );

    $ticket = $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->post('/api/v1/support/tickets', [
            'topic' => 'organization',
            'subject' => 'Вопрос с изображением',
            'message' => 'Посмотрите приложенный снимок.',
            'attachments' => [$image],
        ])
        ->assertCreated()
        ->json('data');

    $attachmentId = $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/support/tickets/'.$ticket['id'])
        ->assertOk()
        ->json('data.messages.0.attachments.0.id');

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->get('/api/v1/support/attachments/'.$attachmentId)
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->getJson('/api/v1/support/attachments/'.$attachmentId)
        ->assertNotFound();
});
