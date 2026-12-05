<?php

declare(strict_types=1);

use App\Enums\Role;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BookingFixtures;
use Tests\Support\TenantFixtures;

uses(DatabaseMigrations::class);

it('serves uploaded organization chat images using the tenant in the attachment URL', function () {
    Storage::fake('local');
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];
    $png = (string) base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/rWQAAAAASUVORK5CYII=',
    );

    $response = $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->post('/api/v1/organization-chat/messages', [
            'message' => 'Проверка изображения.',
            'attachments' => [
                UploadedFile::fake()->createWithContent('clipboard-image.png', $png),
            ],
        ])
        ->assertCreated();

    $attachmentUrl = $response->json('data.messages.0.attachments.0.url');
    expect($attachmentUrl)->toContain('/api/v1/organization-chat/attachments/')
        ->toContain('?tenant='.$fixtures['tenant']->slug);

    $this->flushHeaders();
    $this->actingAs($fixtures['customer'])
        ->get($attachmentUrl)
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');
});

it('keeps one customer chat with the organization and tracks unread messages by assignment', function () {
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];
    $manager = TenantFixtures::createMember($fixtures['tenant'], role: Role::Manager);

    $created = $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/organization-chat/messages', [
            'message' => 'Нужна консультация по услуге.',
        ])
        ->assertCreated()
        ->assertJsonPath('data.messages.0.body', 'Нужна консультация по услуге.')
        ->json('data');
    $chatId = $created['id'];

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/organization-chat/messages', [
            'message' => 'Добавлю ещё один вопрос.',
        ])
        ->assertCreated()
        ->assertJsonPath('data.id', $chatId);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/organization-chat/unread-count')
        ->assertOk()
        ->assertJsonPath('data.count', 2);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson("/api/v1/manage/client-chats/{$chatId}")
        ->assertOk()
        ->assertJsonPath('data.messages.0.is_new', true);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/organization-chat/unread-count')
        ->assertOk()
        ->assertJsonPath('data.count', 2);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->postJson("/api/v1/manage/client-chats/{$chatId}/claim")
        ->assertOk()
        ->assertJsonPath('data.assigned_to', $fixtures['owner']->name);

    $this->actingAs($manager)
        ->withHeaders($headers)
        ->getJson('/api/v1/organization-chat/unread-count')
        ->assertOk()
        ->assertJsonPath('data.count', 0);

    $this->actingAs($manager)
        ->withHeaders($headers)
        ->postJson("/api/v1/manage/client-chats/{$chatId}/claim")
        ->assertConflict();

    $this->actingAs($manager)
        ->withHeaders($headers)
        ->postJson("/api/v1/manage/client-chats/{$chatId}/messages", [
            'message' => 'Попробую ответить без назначения.',
        ])
        ->assertForbidden();

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson("/api/v1/manage/client-chats/{$chatId}")
        ->assertOk()
        ->assertJsonPath('data.messages.0.is_new', true);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/organization-chat/unread-count')
        ->assertOk()
        ->assertJsonPath('data.count', 0);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->postJson("/api/v1/manage/client-chats/{$chatId}/messages", [
            'message' => 'Конечно, готовы помочь.',
        ])
        ->assertOk();

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->getJson('/api/v1/organization-chat/unread-count')
        ->assertOk()
        ->assertJsonPath('data.count', 1);

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->getJson('/api/v1/organization-chat')
        ->assertOk()
        ->assertJsonPath('data.messages.2.body', 'Конечно, готовы помочь.')
        ->assertJsonPath('data.messages.2.is_new', true);

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->getJson('/api/v1/organization-chat/unread-count')
        ->assertOk()
        ->assertJsonPath('data.count', 0);

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->getJson('/api/v1/support/tickets')
        ->assertOk()
        ->assertJsonMissing(['kind' => 'organization_chat']);
});
