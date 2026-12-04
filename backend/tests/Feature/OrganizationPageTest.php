<?php

declare(strict_types=1);

use App\Enums\Role;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
    $initialDrafts = $this->actingAs($owner)
        ->withHeaders($headers)
        ->getJson('/api/v1/manage/organization-page')
        ->assertOk()
        ->assertJsonCount(1, 'data.drafts')
        ->json('data.drafts');
    $draftId = $initialDrafts[0]['id'];

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson("/api/v1/manage/organization-page/drafts/{$draftId}", [
            ...organizationPageTestPayload(),
            'name' => 'Основной',
        ])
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
        ->putJson("/api/v1/manage/organization-page/drafts/{$draftId}", [
            ...organizationPageTestPayload(),
            'name' => 'Недоступный',
        ])
        ->assertForbidden();

    $secondDraft = $this->actingAs($owner)
        ->withHeaders($headers)
        ->postJson('/api/v1/manage/organization-page/drafts', [
            'source_draft_id' => $draftId,
        ])
        ->assertCreated()
        ->assertJsonCount(2, 'data.drafts')
        ->json('data.draft');
    $thirdDraft = $this->actingAs($owner)
        ->withHeaders($headers)
        ->postJson('/api/v1/manage/organization-page/drafts', [
            'source_draft_id' => $secondDraft['id'],
        ])
        ->assertCreated()
        ->assertJsonCount(3, 'data.drafts')
        ->json('data.draft');
    $this->actingAs($owner)
        ->withHeaders($headers)
        ->postJson('/api/v1/manage/organization-page/drafts', [
            'source_draft_id' => $thirdDraft['id'],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['drafts']);

    $secondPage = organizationPageTestPayload('standard');
    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson("/api/v1/manage/organization-page/drafts/{$secondDraft['id']}", [
            ...$secondPage,
            'name' => 'Летний вариант',
        ])
        ->assertOk()
        ->assertJsonPath('data.draft.name', 'Летний вариант');

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->postJson("/api/v1/manage/organization-page/drafts/{$secondDraft['id']}/publish")
        ->assertOk()
        ->assertJsonPath('data.is_published', true);

    $this->withHeaders($headers)
        ->getJson('/api/v1/organization-page')
        ->assertOk()
        ->assertJsonPath('data.theme', 'standard')
        ->assertJsonPath('data.blocks.0.title', 'Добро пожаловать')
        ->assertJsonPath('data.is_published', true);

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->deleteJson("/api/v1/manage/organization-page/drafts/{$thirdDraft['id']}")
        ->assertOk()
        ->assertJsonCount(2, 'data.drafts');

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->deleteJson("/api/v1/manage/organization-page/drafts/{$secondDraft['id']}")
        ->assertOk()
        ->assertJsonCount(1, 'data.drafts');
    $this->actingAs($owner)
        ->withHeaders($headers)
        ->deleteJson("/api/v1/manage/organization-page/drafts/{$draftId}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['drafts']);
});

it('rejects unsupported themes and unsafe image links', function () {
    $tenant = TenantFixtures::createTenant('page-validation-test');
    $owner = TenantFixtures::createMember($tenant, ['username' => 'page-validator']);
    TenantFixtures::activate($tenant);
    $headers = ['X-Tenant-Slug' => $tenant->slug];
    $draftId = $this->actingAs($owner)
        ->withHeaders($headers)
        ->getJson('/api/v1/manage/organization-page')
        ->assertOk()
        ->json('data.drafts.0.id');

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson("/api/v1/manage/organization-page/drafts/{$draftId}", [
            ...organizationPageTestPayload('unknown'),
            'name' => 'Некорректная тема',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['theme']);

    $payload = organizationPageTestPayload();
    $payload['blocks'][1]['url'] = 'javascript:alert(1)';

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson("/api/v1/manage/organization-page/drafts/{$draftId}", [
            ...$payload,
            'name' => 'Некорректная ссылка',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['blocks.1.url']);
});

it('restricts organization page buttons to internal destinations', function () {
    $tenant = TenantFixtures::createTenant('page-button-test');
    $owner = TenantFixtures::createMember($tenant, ['username' => 'page-button-owner']);
    TenantFixtures::activate($tenant);
    $headers = ['X-Tenant-Slug' => $tenant->slug];
    $draftId = $this->actingAs($owner)
        ->withHeaders($headers)
        ->getJson('/api/v1/manage/organization-page')
        ->assertOk()
        ->json('data.drafts.0.id');
    $payload = [
        'theme' => 'standard',
        'blocks' => [[
            'id' => 'reviews-link',
            'type' => 'button',
            'title' => null,
            'body' => null,
            'url' => null,
            'destination' => 'reviews',
            'label' => 'Отзывы',
            'align' => 'left',
        ]],
    ];

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson("/api/v1/manage/organization-page/drafts/{$draftId}", [
            ...$payload,
            'name' => 'Кнопка отзывов',
        ])
        ->assertOk()
        ->assertJsonPath('data.draft.blocks.0.destination', 'reviews');

    $payload['blocks'][0]['url'] = 'https://example.com';
    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson("/api/v1/manage/organization-page/drafts/{$draftId}", [
            ...$payload,
            'name' => 'Внешняя ссылка',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['blocks.0.url']);

    $payload['blocks'][0]['url'] = null;
    $payload['blocks'][0]['destination'] = 'https://example.com';
    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson("/api/v1/manage/organization-page/drafts/{$draftId}", [
            ...$payload,
            'name' => 'Произвольное назначение',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['blocks.0.destination']);
});

it('saves map locations only from the current tenant', function () {
    $tenant = TenantFixtures::createTenant('page-map-locations-test');
    $owner = TenantFixtures::createMember($tenant, ['username' => 'page-map-owner']);
    $location = TenantFixtures::createLocation($tenant, 'Main');
    TenantFixtures::activate($tenant);
    $headers = ['X-Tenant-Slug' => $tenant->slug];
    $draftId = $this->actingAs($owner)
        ->withHeaders($headers)
        ->getJson('/api/v1/manage/organization-page')
        ->assertOk()
        ->json('data.drafts.0.id');
    $mapBlock = [
        'id' => 'branch-map',
        'type' => 'map',
        'title' => 'Филиалы',
        'body' => null,
        'url' => null,
        'location_ids' => [$location->getKey()],
        'label' => null,
        'align' => 'left',
    ];
    $payload = [
        'theme' => 'standard',
        'layouts' => array_fill_keys(['desktop', 'mobile', 'telegram'], [$mapBlock]),
    ];

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson("/api/v1/manage/organization-page/drafts/{$draftId}", [
            ...$payload,
            'name' => 'Карта филиала',
        ])
        ->assertOk()
        ->assertJsonPath('data.draft.layouts.desktop.0.location_ids.0', $location->getKey());

    $otherTenant = TenantFixtures::createTenant('foreign-page-map-tenant');
    TenantFixtures::activate($otherTenant);
    $foreignLocation = TenantFixtures::createLocation($otherTenant, 'Foreign');
    TenantFixtures::activate($tenant);

    $payload['layouts']['desktop'][0]['location_ids'] = [$foreignLocation->getKey()];
    $payload['layouts']['mobile'][0]['location_ids'] = [$foreignLocation->getKey()];
    $payload['layouts']['telegram'][0]['location_ids'] = [$foreignLocation->getKey()];
    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson("/api/v1/manage/organization-page/drafts/{$draftId}", [
            ...$payload,
            'name' => 'Чужой филиал',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['layouts.desktop.0.location_ids.0']);
});

it('saves and publishes independent layouts for each page variant', function () {
    $tenant = TenantFixtures::createTenant('page-layouts-test');
    $owner = TenantFixtures::createMember($tenant, ['username' => 'page-layout-owner']);
    TenantFixtures::activate($tenant);
    $headers = ['X-Tenant-Slug' => $tenant->slug];
    $draftId = $this->actingAs($owner)
        ->withHeaders($headers)
        ->getJson('/api/v1/manage/organization-page')
        ->assertOk()
        ->json('data.drafts.0.id');
    $desktop = organizationPageTestPayload()['blocks'];
    $desktop[] = [
        'id' => 'about-left',
        'type' => 'text',
        'position' => 'left',
        'row_id' => 'about-row',
    ];
    $desktop[] = [
        'id' => 'about-right',
        'type' => 'services',
        'position' => 'right',
        'row_id' => 'about-row',
    ];
    $desktop[] = [
        'id' => 'legacy-left',
        'type' => 'text',
        'position' => 'left',
    ];
    $desktop[] = [
        'id' => 'legacy-right',
        'type' => 'services',
        'position' => 'right',
    ];
    $desktop[] = [
        'id' => 'hours-block',
        'type' => 'hours',
        'title' => 'График',
        'body' => null,
        'hours_mode' => 'today_tomorrow',
    ];
    $mobile = [[
        'id' => 'mobile-title',
        'type' => 'heading',
        'title' => 'Мобильная версия',
        'body' => null,
        'url' => null,
        'label' => null,
        'align' => 'left',
        'position' => 'left',
        'row_id' => 'mobile-row',
    ]];
    $telegram = [[
        'id' => 'telegram-title',
        'type' => 'heading',
        'title' => 'Версия Telegram',
        'body' => null,
        'url' => null,
        'label' => null,
        'align' => 'left',
        'position' => 'right',
        'row_id' => 'telegram-row',
    ]];

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson("/api/v1/manage/organization-page/drafts/{$draftId}", [
            'name' => 'Разные макеты',
            'theme' => 'standard',
            'same_layout' => false,
            'layouts' => [
                'desktop' => $desktop,
                'mobile' => $mobile,
                'telegram' => $telegram,
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.draft.same_layout', false)
        ->assertJsonPath('data.draft.layouts.desktop.2.row_id', 'about-row')
        ->assertJsonPath('data.draft.layouts.desktop.3.row_id', 'about-row')
        ->assertJsonPath('data.draft.layouts.desktop.4.row_id', 'legacy-left')
        ->assertJsonPath('data.draft.layouts.desktop.5.row_id', 'legacy-right')
        ->assertJsonPath('data.draft.layouts.desktop.6.hours_mode', 'today_tomorrow')
        ->assertJsonPath('data.draft.layouts.mobile.0.title', 'Мобильная версия')
        ->assertJsonPath('data.draft.layouts.telegram.0.title', 'Мобильная версия')
        ->assertJsonPath('data.draft.layouts.telegram.0.position', 'left')
        ->assertJsonPath('data.draft.layouts.telegram.0.row_id', 'mobile-row');

    $copy = $this->actingAs($owner)
        ->withHeaders($headers)
        ->postJson('/api/v1/manage/organization-page/drafts', [
            'source_draft_id' => $draftId,
        ])
        ->assertCreated()
        ->assertJsonPath('data.draft.same_layout', false)
        ->json('data.draft');

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->postJson("/api/v1/manage/organization-page/drafts/{$copy['id']}/publish")
        ->assertOk();

    $this->withHeaders($headers)
        ->getJson('/api/v1/organization-page')
        ->assertOk()
        ->assertJsonPath('data.same_layout', false)
        ->assertJsonPath('data.layouts.mobile.0.title', 'Мобильная версия')
        ->assertJsonPath('data.layouts.telegram.0.title', 'Мобильная версия')
        ->assertJsonPath('data.layouts.telegram.0.position', 'left')
        ->assertJsonPath('data.blocks.0.title', 'Добро пожаловать');
});

it('limits organization image uploads to five files', function () {
    Storage::fake('local');
    $tenant = TenantFixtures::createTenant('page-images-test');
    $owner = TenantFixtures::createMember($tenant, ['username' => 'page-images-owner']);
    TenantFixtures::activate($tenant);
    $headers = [
        'X-Tenant-Slug' => $tenant->slug,
        'Accept' => 'application/json',
    ];
    $png = (string) base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/rWQAAAAASUVORK5CYII=',
    );

    $imageId = null;
    foreach (range(1, 5) as $index) {
        $response = $this->actingAs($owner)
            ->withHeaders($headers)
            ->post('/api/v1/manage/organization-page/images', [
                'image' => UploadedFile::fake()->createWithContent("photo-{$index}.png", $png),
            ])
            ->assertCreated();

        if ($index === 1) {
            $imageId = $response->json('data.image');
        }
    }

    $this->get("/api/v1/organization-page/images/{$imageId}?tenant={$tenant->slug}")
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->post('/api/v1/manage/organization-page/images', [
            'image' => UploadedFile::fake()->createWithContent('photo-6.png', $png),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['image']);
});

it('preserves an existing single draft when upgrading it to the draft collection', function () {
    $tenant = TenantFixtures::createTenant('page-legacy-test');
    $owner = TenantFixtures::createMember($tenant, ['username' => 'page-legacy-owner']);
    TenantFixtures::activate($tenant);
    $tenant->settings = [
        'public_page' => [
            'draft' => organizationPageTestPayload('friendly'),
        ],
    ];
    $tenant->save();
    $headers = ['X-Tenant-Slug' => $tenant->slug];

    $draftId = $this->actingAs($owner)
        ->withHeaders($headers)
        ->getJson('/api/v1/manage/organization-page')
        ->assertOk()
        ->assertJsonCount(1, 'data.drafts')
        ->assertJsonPath('data.drafts.0.theme', 'friendly')
        ->assertJsonPath('data.drafts.0.same_layout', true)
        ->assertJsonPath('data.drafts.0.layouts.mobile.0.title', 'Добро пожаловать')
        ->assertJsonPath('data.drafts.0.layouts.telegram.0.title', 'Добро пожаловать')
        ->json('data.drafts.0.id');

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson("/api/v1/manage/organization-page/drafts/{$draftId}", [
            ...organizationPageTestPayload('friendly'),
            'name' => 'Сохранённый вариант',
        ])
        ->assertOk()
        ->assertJsonPath('data.draft.name', 'Сохранённый вариант');

    $storedPage = $tenant->fresh()->settings['public_page'];

    expect($storedPage)->toHaveKey('drafts');
    expect(array_key_exists('draft', $storedPage))->toBeFalse();
});

it('migrates existing variants to the desktop blocks when shared layout is enabled', function () {
    $tenant = TenantFixtures::createTenant('page-layout-migration-test');
    $owner = TenantFixtures::createMember($tenant, ['username' => 'page-layout-migration-owner']);
    TenantFixtures::activate($tenant);
    $desktop = [
        [
            'id' => 'intro',
            'type' => 'heading',
            'title' => 'Desktop title',
            'position' => 'left',
            'row_id' => 'desktop-row',
        ],
        [
            'id' => 'cta',
            'type' => 'button',
            'title' => null,
            'body' => null,
            'destination' => 'booking',
            'label' => 'Записаться',
            'align' => 'left',
            'position' => 'right',
            'row_id' => 'desktop-row',
        ],
    ];
    $mobile = $desktop;
    $mobile[0]['id'] = 'mobile-intro';
    $mobile[1]['id'] = 'mobile-cta';
    $mobile[0]['title'] = 'Mobile title';
    $mobile[0]['position'] = 'full';
    $mobile[0]['row_id'] = 'mobile-row';
    $telegram = $desktop;
    $telegram[0]['id'] = 'telegram-intro';
    $telegram[1]['id'] = 'telegram-cta';
    $telegram[0]['title'] = 'Telegram title';
    $telegram[0]['position'] = 'right';
    $telegram[0]['row_id'] = 'telegram-row';
    $layouts = [
        'desktop' => $desktop,
        'mobile' => $mobile,
        'telegram' => $telegram,
    ];
    $legacyDraft = [
        'id' => '00000000-0000-4000-8000-000000000001',
        'name' => 'Существующий черновик',
        'theme' => 'standard',
        'layouts' => $layouts,
        'created_at' => now()->toIso8601String(),
        'updated_at' => now()->toIso8601String(),
    ];
    $tenant->settings = [
        'public_page' => [
            'drafts' => [$legacyDraft],
            'published' => [
                'theme' => 'standard',
                'layouts' => $layouts,
            ],
        ],
    ];
    $tenant->save();
    $headers = ['X-Tenant-Slug' => $tenant->slug];

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->getJson('/api/v1/manage/organization-page')
        ->assertOk()
        ->assertJsonPath('data.drafts.0.same_layout', true)
        ->assertJsonCount(2, 'data.drafts.0.layouts.mobile')
        ->assertJsonPath('data.drafts.0.layouts.mobile.0.id', 'intro')
        ->assertJsonPath('data.drafts.0.layouts.mobile.0.title', 'Desktop title')
        ->assertJsonPath('data.drafts.0.layouts.mobile.0.position', 'left')
        ->assertJsonPath('data.drafts.0.layouts.mobile.0.row_id', 'desktop-row')
        ->assertJsonPath('data.drafts.0.layouts.telegram.0.id', 'intro')
        ->assertJsonPath('data.drafts.0.layouts.telegram.0.title', 'Desktop title')
        ->assertJsonPath('data.drafts.0.layouts.telegram.0.position', 'left')
        ->assertJsonPath('data.drafts.0.layouts.telegram.0.row_id', 'desktop-row');

    $storedPage = $tenant->fresh()->settings['public_page'];
    expect($storedPage['drafts'][0]['layouts']['mobile'])
        ->toEqual($storedPage['drafts'][0]['layouts']['desktop']);
    expect($storedPage['drafts'][0]['layouts']['telegram'])
        ->toEqual($storedPage['drafts'][0]['layouts']['desktop']);

    $this->withHeaders($headers)
        ->getJson('/api/v1/organization-page')
        ->assertOk()
        ->assertJsonPath('data.same_layout', true)
        ->assertJsonPath('data.layouts.mobile.0.position', 'left')
        ->assertJsonPath('data.layouts.telegram.0.position', 'left');
});
