<?php

declare(strict_types=1);

use App\Enums\PlatformRole;
use App\Enums\Role;
use App\Models\Location;
use App\Models\PlatformUser;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BookingFixtures;
use Tests\Support\TenantFixtures;

uses(DatabaseMigrations::class);

it('lists active organizations and their review totals on the public directory', function () {
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant-Slug' => $fixtures['tenant']->slug];

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/reviews', [
            'rating' => 5,
            'body' => 'Excellent service and easy booking.',
        ])
        ->assertCreated();

    $directory = $this->getJson('/api/v1/directory')
        ->assertOk()
        ->json('data');
    $organization = collect($directory)->firstWhere('slug', $fixtures['tenant']->slug);

    expect($organization)
        ->not->toBeNull()
        ->and($organization['reviews_count'])->toBe(1)
        ->and($organization['rating'])->toBe(5);
});

it('caps directory map markers and prioritizes one branch per organization', function () {
    $first = TenantFixtures::createTenant('directory-map-first');
    TenantFixtures::activate($first);
    foreach (range(0, 100) as $index) {
        Location::query()->create([
            'name' => "Branch {$index}",
            'timezone' => 'UTC',
            'latitude' => 55.7 + ($index / 10000),
            'longitude' => 37.6 + ($index / 10000),
            'is_active' => true,
        ]);
    }

    $second = TenantFixtures::createTenant('directory-map-second');
    TenantFixtures::activate($second);
    Location::query()->create([
        'name' => 'Second organization branch',
        'timezone' => 'UTC',
        'latitude' => 56.0,
        'longitude' => 38.0,
        'is_active' => true,
    ]);

    $data = $this->getJson('/api/v1/directory/map')
        ->assertOk()
        ->assertJsonCount(100, 'data.markers')
        ->json('data');

    expect($data['organizations_count'])->toBe(2)
        ->and(array_unique(array_column(array_slice($data['markers'], 0, 2), 'organization_id')))
        ->toHaveCount(2)
        ->and($data['coverage']['percentage'])->toBeGreaterThanOrEqual(80);
});

it('allows only an organization owner to manage its public directory icon', function () {
    Storage::fake('local');
    $tenant = TenantFixtures::createTenant('directory-icon-test');
    $owner = TenantFixtures::createMember($tenant, ['username' => 'directory-icon-owner']);
    $manager = TenantFixtures::createMember(
        $tenant,
        ['username' => 'directory-icon-manager'],
        Role::Manager,
    );
    TenantFixtures::activate($tenant);
    Location::query()->create([
        'name' => 'Main branch',
        'timezone' => 'UTC',
        'latitude' => 55.75,
        'longitude' => 37.61,
        'is_active' => true,
    ]);
    $headers = [
        'X-Tenant-Slug' => $tenant->slug,
        'Accept' => 'application/json',
    ];
    $png = (string) base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/rWQAAAAASUVORK5CYII=',
    );

    $this->actingAs($manager)
        ->withHeaders($headers)
        ->post('/api/v1/manage/organization-icon', [
            'image' => UploadedFile::fake()->createWithContent('icon.png', $png),
        ])
        ->assertForbidden();

    $this->actingAs($manager)
        ->withHeaders($headers)
        ->putJson('/api/v1/manage/organization-icon', ['description' => 'Описание филиалов'])
        ->assertForbidden();

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson('/api/v1/manage/organization-icon', [
            'description' => 'Уютный салон в центре',
            'slogan' => 'Запишитесь онлайн уже сейчас',
        ])
        ->assertOk()
        ->assertJsonPath('data.description', 'Уютный салон в центре')
        ->assertJsonPath('data.slogan', 'Запишитесь онлайн уже сейчас');

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->putJson('/api/v1/manage/organization-icon', ['slogan' => str_repeat('а', 36)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('slogan');

    $this->getJson('/api/v1/directory')
        ->assertOk()
        ->assertJsonPath('data.0.description', 'Уютный салон в центре');

    $this->getJson('/api/v1/directory/map')
        ->assertOk()
        ->assertJsonPath('data.markers.0.description', 'Уютный салон в центре');

    $iconUrl = $this->actingAs($owner)
        ->withHeaders($headers)
        ->post('/api/v1/manage/organization-icon', [
            'image' => UploadedFile::fake()->createWithContent('icon.png', $png),
        ])
        ->assertCreated()
        ->assertJsonPath('data.description', 'Уютный салон в центре')
        ->json('data.icon_url');

    $this->withHeaders($headers)
        ->getJson('/api/v1/tenant')
        ->assertOk()
        ->assertJsonPath('data.icon_url', $iconUrl)
        ->assertJsonPath('data.slogan', 'Запишитесь онлайн уже сейчас');

    $this->get($iconUrl)
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');

    $this->actingAs($owner)
        ->withHeaders($headers)
        ->deleteJson('/api/v1/manage/organization-icon')
        ->assertOk()
        ->assertJsonPath('data.icon_url', null);

    $this->get($iconUrl)->assertNotFound();
});

it('lets owners choose up to three directory filters per category and filters public results', function () {
    $target = TenantFixtures::createTenant('directory-tags-target');
    $targetOwner = TenantFixtures::createMember($target, ['username' => 'directory-tags-owner']);
    $other = TenantFixtures::createTenant('directory-tags-other');
    TenantFixtures::activate($target);

    $this->actingAs($targetOwner)
        ->withHeader('X-Tenant-Slug', $target->slug)
        ->putJson('/api/v1/manage/organization-icon', [
            'directory_tags' => [
                'service_types' => ['beauty', 'health'],
                'service_formats' => ['online'],
                'audiences' => ['women'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.directory_tags.service_types.0', 'beauty');

    $directory = $this->getJson('/api/v1/directory?'.http_build_query([
        'filters' => ['service_types' => ['beauty']],
    ]))
        ->assertOk()
        ->json('data');
    expect(collect($directory)->pluck('slug')->all())->toContain($target->slug)
        ->and(collect($directory)->pluck('slug')->all())->not->toContain($other->slug);

    $this->actingAs($targetOwner)
        ->withHeader('X-Tenant-Slug', $target->slug)
        ->putJson('/api/v1/manage/organization-icon', [
            'directory_tags' => [
                'service_types' => ['beauty', 'health', 'fitness', 'auto'],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('directory_tags.service_types');
});

it('allows a registered member to update one organization review', function () {
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant-Slug' => $fixtures['tenant']->slug];
    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/reviews', [
            'rating' => 3,
            'body' => 'The service was okay.',
        ])
        ->assertCreated();

    $this->actingAs($fixtures['customer'])
        ->withHeaders($headers)
        ->postJson('/api/v1/reviews', [
            'rating' => 5,
            'body' => 'The second visit was much better.',
        ])
        ->assertOk()
        ->assertJsonPath('data.rating', 5);

    $this->withHeaders($headers)
        ->getJson('/api/v1/reviews')
        ->assertOk()
        ->assertJsonPath('data.rating', 5)
        ->assertJsonPath('data.reviews_count', 1)
        ->assertJsonPath('data.user_review.body', 'The second visit was much better.');
});

it('lets platform operators publish news for the public home page', function () {
    $operator = PlatformUser::query()->create([
        'name' => 'Platform operator',
        'username' => 'news-operator',
        'password' => 'a-strong-password',
        'role' => PlatformRole::Operator,
    ]);

    $this->actingAs($operator, 'platform')
        ->postJson('/api/v1/platform/news', [
            'title' => 'Platform update',
            'body' => 'A new feature is now available.',
            'published' => true,
        ])
        ->assertCreated();

    $this->getJson('/api/v1/news')
        ->assertOk()
        ->assertJsonPath('data.0.title', 'Platform update');

    $articleId = $this->getJson('/api/v1/news')->json('data.0.id');
    $this->getJson('/api/v1/news/'.$articleId)
        ->assertOk()
        ->assertJsonPath('data.body', 'A new feature is now available.');

    $draft = $this->actingAs($operator, 'platform')
        ->postJson('/api/v1/platform/news', [
            'title' => 'Unpublished draft',
            'body' => 'This article is not public yet.',
            'published' => false,
        ])
        ->assertCreated()
        ->json('data');
    $this->getJson('/api/v1/news/'.$draft['id'])->assertNotFound();
});

it('allows a registered user to publish one review about the platform', function () {
    $fixtures = BookingFixtures::bookable();
    $sessionKey = Auth::guard('web')->getName();

    $this->actingAs($fixtures['customer'])
        ->withSession([$sessionKey => $fixtures['customer']->getAuthIdentifier()])
        ->postJson('/api/v1/platform-reviews', [
            'rating' => 4,
            'body' => 'The platform makes booking simple.',
        ])
        ->assertCreated()
        ->assertJsonPath('data.rating', 4);

    $this->getJson('/api/v1/platform-reviews')
        ->assertOk()
        ->assertJsonPath('data.authenticated', true)
        ->assertJsonPath('data.reviews_count', 1)
        ->assertJsonPath('data.user_review.body', 'The platform makes booking simple.');
});
