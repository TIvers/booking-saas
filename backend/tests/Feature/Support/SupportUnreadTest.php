<?php

declare(strict_types=1);

use App\Enums\PlatformRole;
use App\Models\PlatformUser;
use App\Models\SupportMessage;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\Support\BookingFixtures;
use Tests\Support\TenantFixtures;

uses(DatabaseMigrations::class);

it('keeps platform replies unread until the requester opens the conversation', function () {
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];
    $ticket = $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->postJson('/api/v1/support/tickets', [
            'topic' => 'organization',
            'subject' => 'Unread support reply',
            'message' => 'Please help with this question.',
        ])
        ->assertCreated()
        ->json('data');

    $platformUser = PlatformUser::query()->create([
        'name' => 'Support operator',
        'username' => 'support-operator',
        'password' => 'a-strong-password',
        'role' => PlatformRole::Operator,
    ]);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/support/unread-count')
        ->assertOk()
        ->assertJsonPath('data.count', 0);

    TenantFixtures::activate($fixtures['tenant']);
    SupportMessage::query()->create([
        'ticket_id' => $ticket['id'],
        'sender_type' => 'platform_user',
        'sender_platform_user_id' => $platformUser->getKey(),
        'body' => 'We are looking into this.',
    ]);
    SupportMessage::query()->create([
        'ticket_id' => $ticket['id'],
        'sender_type' => 'platform_user',
        'sender_platform_user_id' => $platformUser->getKey(),
        'body' => 'We found a solution.',
    ]);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/support/unread-count')
        ->assertOk()
        ->assertJsonPath('data.count', 2);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/support/tickets')
        ->assertOk()
        ->assertJsonPath('data.0.unread_messages_count', 2);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/support/tickets/'.$ticket['id'])
        ->assertOk()
        ->assertJsonPath('data.unread_messages_count', 0);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/support/unread-count')
        ->assertOk()
        ->assertJsonPath('data.count', 0);

    TenantFixtures::activate($fixtures['tenant']);
    SupportMessage::query()->create([
        'ticket_id' => $ticket['id'],
        'sender_type' => 'platform_user',
        'sender_platform_user_id' => $platformUser->getKey(),
        'body' => 'There is a new update.',
    ]);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/support/unread-count')
        ->assertOk()
        ->assertJsonPath('data.count', 1);
});
