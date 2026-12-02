<?php

declare(strict_types=1);

use App\Enums\Role;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\Support\TenantFixtures;

uses(DatabaseMigrations::class);

function organizationPageTestPayload(string $theme = 'brutal'): array
{
    return [
        'theme' => $theme,
        'blocks' => [
            [
                'id' => 'welcome',
                'type' => 'heading',
                'title' => 'Добро пожаловать',
                'body' => 'Наша организация',
                'url' => null,
                'label' => null,
                'align' => 'center',
            ],
            [
                'id' => 'photo',
                'type' => 'image',
                'title' => 'Интерьер',
                'body' => null,
                'url' => 'https://example.com/photo.webp',
                'label' => null,
                'align' => null,
            ],
        ],
    ];
}

it('lets only the tenant owner save and publish the organization page', function () {
    $tenant = TenantFixtures::createTenant('page-owner-test');
    $owner = TenantFixtures::createMember($tenant, ['username' => 'page-owner']);
    $manager = TenantFixtures::createMember(
        $tenant,
        ['username' => 'page-manager'],
        Role::Manager,
    );
    $headers = ['X-Tenant-Slug' => $tenant->slug];
    TenantFixtures::activate($tenant);

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson('/api/v1/manage/organization-page/draft', organizationPageTestPayload())
        ->assertOk()
        ->assertJsonPath('data.draft.theme', 'brutal')
        ->assertJsonPath('data.is_published', false);

    $this->withHeaders($headers)
        ->getJson('/api/v1/organization-page')
        ->assertOk()
        ->assertJsonPath('data.theme', 'standard')
        ->assertJsonPath('data.is_published', false);

    $this->actingAs($manager)
        ->withHeaders($headers)
        ->putJson('/api/v1/manage/organization-page/draft', organizationPageTestPayload())
        ->assertForbidden();

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->postJson('/api/v1/manage/organization-page/publish')
        ->assertOk()
        ->assertJsonPath('data.is_published', true);

    $this->withHeaders($headers)
        ->getJson('/api/v1/organization-page')
        ->assertOk()
        ->assertJsonPath('data.theme', 'brutal')
        ->assertJsonPath('data.blocks.0.title', 'Добро пожаловать')
        ->assertJsonPath('data.is_published', true);
});

it('rejects unsupported themes and unsafe image links', function () {
    $tenant = TenantFixtures::createTenant('page-validation-test');
    $owner = TenantFixtures::createMember($tenant, ['username' => 'page-validator']);
    TenantFixtures::activate($tenant);
    $headers = ['X-Tenant-Slug' => $tenant->slug];

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson('/api/v1/manage/organization-page/draft', organizationPageTestPayload('unknown'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['theme']);

    $payload = organizationPageTestPayload();
    $payload['blocks'][1]['url'] = 'javascript:alert(1)';

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson('/api/v1/manage/organization-page/draft', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['blocks.1.url']);
});
