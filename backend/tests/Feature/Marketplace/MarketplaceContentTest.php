<?php

declare(strict_types=1);

use App\Enums\PlatformRole;
use App\Models\OrganizationReview;
use App\Models\PlatformUser;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Auth;
use Tests\Support\BookingFixtures;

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

    expect(OrganizationReview::query()->count())->toBe(1);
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
