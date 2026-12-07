<?php

declare(strict_types=1);

use App\Jobs\SendTenantTelegramMessage;
use App\Models\Membership;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\TenantFixtures;

uses(DatabaseMigrations::class);

it('keeps notification preferences and unread state scoped to each tenant member', function () {
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];
    TenantFixtures::activate($fixtures['tenant']);
    $notification = UserNotification::query()->create([
        'user_id' => $fixtures['owner']->getKey(),
        'message' => 'Новая запись для организации.',
        'created_at' => now(),
    ]);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/notifications/preferences')
        ->assertOk()
        ->assertJsonPath('data.browser_toasts_enabled', false)
        ->assertJsonPath('data.telegram_notifications_enabled', false);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->putJson('/api/v1/notifications/preferences', [
            'browser_toasts_enabled' => true,
            'telegram_notifications_enabled' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.browser_toasts_enabled', true)
        ->assertJsonPath('data.telegram_notifications_enabled', true);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/notifications/unread-count')
        ->assertOk()
        ->assertJsonPath('data.count', 1);

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->getJson('/api/v1/notifications')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->patchJson('/api/v1/notifications/'.$notification->getKey().'/read')
        ->assertNotFound();

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->postJson('/api/v1/notifications/read-all')
        ->assertOk()
        ->assertJsonPath('data.updated', 1);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/notifications/unread-count')
        ->assertOk()
        ->assertJsonPath('data.count', 0);

    TenantFixtures::activate($fixtures['tenant']);
    $membership = Membership::query()
        ->where('user_id', $fixtures['owner']->getKey())
        ->firstOrFail();
    expect($membership->browser_toasts_enabled)->toBeTrue()
        ->and($membership->telegram_notifications_enabled)->toBeTrue();
});

it('notifies the organization about a new booking and queues opted-in Telegram delivery', function () {
    Queue::fake();
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];
    TenantFixtures::activate($fixtures['tenant']);
    Membership::query()
        ->where('user_id', $fixtures['owner']->getKey())
        ->firstOrFail()
        ->update(['telegram_notifications_enabled' => true]);

    $booking = $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/bookings', [
            'staff_id' => $fixtures['staff']->getKey(),
            'service_id' => $fixtures['service']->getKey(),
            'starts_at' => $fixtures['starts_at']->toIso8601String(),
        ])
        ->assertCreated()
        ->json('data');

    TenantFixtures::activate($fixtures['tenant']);
    $notification = UserNotification::query()
        ->where('user_id', $fixtures['owner']->getKey())
        ->where('booking_id', $booking['id'])
        ->firstOrFail();
    expect($notification->message)->toContain('Новая запись')
        ->and($notification->read_at)->toBeNull();

    Queue::assertPushed(
        SendTenantTelegramMessage::class,
        fn (SendTenantTelegramMessage $job): bool => $job->tenantId === (int) $fixtures['tenant']->getKey()
            && $job->userId === (int) $fixtures['owner']->getKey()
            && str_contains($job->message, 'Новая запись'),
    );

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/bookings/'.$booking['id'].'/cancel', ['reason' => 'Изменились планы.'])
        ->assertOk();

    TenantFixtures::activate($fixtures['tenant']);
    expect(UserNotification::query()
        ->where('user_id', $fixtures['owner']->getKey())
        ->where('booking_id', $booking['id'])
        ->where('message', 'like', 'Отмена записи%')
        ->exists())->toBeTrue();
});

it('queues incoming organization chat messages for opted-in Telegram recipients', function () {
    Queue::fake();
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];
    TenantFixtures::activate($fixtures['tenant']);
    Membership::query()
        ->where('user_id', $fixtures['owner']->getKey())
        ->firstOrFail()
        ->update(['telegram_notifications_enabled' => true]);

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/organization-chat/messages', [
            'message' => 'Подскажите, пожалуйста, свободное время.',
        ])
        ->assertCreated();

    Queue::assertPushed(
        SendTenantTelegramMessage::class,
        fn (SendTenantTelegramMessage $job): bool => $job->tenantId === (int) $fixtures['tenant']->getKey()
            && $job->userId === (int) $fixtures['owner']->getKey()
            && str_contains($job->message, 'Подскажите, пожалуйста, свободное время.'),
    );
});
