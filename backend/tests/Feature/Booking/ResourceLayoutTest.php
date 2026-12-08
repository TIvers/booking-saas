<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BookingFixtures;
use Tests\Support\TenantFixtures;

uses(RefreshDatabase::class);

it('saves restaurant table shapes and prevents overlapping table positions', function () {
    $fixtures = BookingFixtures::bookable();
    $tenant = $fixtures['tenant'];
    $tenant->settings = ['booking_template' => 'restaurant'];
    $tenant->save();
    TenantFixtures::activate($tenant->refresh());
    $headers = ['X-Tenant' => (string) $tenant->getKey()];
    $payload = [
        'location_id' => $fixtures['staff']->location_id,
        'name' => 'Window table',
        'hourly_rate_cents' => 0,
        'deposit_cents' => 0,
        'capacity' => 4,
        'layout_column' => 0,
        'layout_row' => 0,
        'table_shape' => 'round',
    ];

    $firstTable = $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->postJson('/api/v1/resources', $payload)
        ->assertCreated()
        ->assertJsonPath('data.layout_column', 0)
        ->assertJsonPath('data.layout_row', 0)
        ->assertJsonPath('data.table_shape', 'round');

    $secondPayload = $payload;
    $secondPayload['name'] = 'Center table';
    $secondPayload['layout_column'] = 1;
    $secondPayload['table_shape'] = 'rectangle';
    $secondTable = $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->postJson('/api/v1/resources', $secondPayload)
        ->assertCreated()
        ->assertJsonPath('data.table_shape', 'rectangle');

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->patchJson('/api/v1/resources/'.$secondTable->json('data.id'), [
            'layout_column' => 0,
            'layout_row' => 0,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('layout_column');

    expect($firstTable->json('data.id'))->not->toBe($secondTable->json('data.id'));
});

it('allows managers to upload, display, and remove a restaurant table photo', function () {
    Storage::fake('local');
    $fixtures = BookingFixtures::bookable();
    $tenant = $fixtures['tenant'];
    $tenant->settings = ['booking_template' => 'restaurant'];
    $tenant->save();
    TenantFixtures::activate($tenant->refresh());
    $headers = ['X-Tenant-Slug' => $tenant->slug];
    $png = (string) base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/rWQAAAAASUVORK5CYII=',
    );
    $resource = $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->postJson('/api/v1/resources', [
            'location_id' => $fixtures['staff']->location_id,
            'name' => 'Window table',
            'hourly_rate_cents' => 0,
            'deposit_cents' => 0,
            'capacity' => 4,
            'table_shape' => 'round',
        ])
        ->assertCreated();
    $resourceId = $resource->json('data.id');

    $photo = $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->post('/api/v1/resources/'.$resourceId.'/photo', [
            'image' => UploadedFile::fake()->createWithContent('table.png', $png),
        ])
        ->assertCreated();
    $photoUrl = $photo->json('data.photo_url');
    expect($photoUrl)->toContain('/table-photos/'.$resourceId.'?v=');

    $this->get($photoUrl)
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');
    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->getJson('/api/v1/manage/resources')
        ->assertOk()
        ->assertJsonPath('data.0.photo_url', $photoUrl);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->deleteJson('/api/v1/resources/'.$resourceId.'/photo')
        ->assertOk()
        ->assertJsonPath('data.photo_url', null);

    expect(Storage::disk('local')->files("restaurant-table-photos/{$tenant->getKey()}/{$resourceId}"))
        ->toBe([]);
});
