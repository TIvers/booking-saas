<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\DemoTenantSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Hash;
use Tests\Support\TenantFixtures;

uses(DatabaseMigrations::class);

it('preserves demo owner credentials and profile on repeated deployment seeding', function () {
    config()->set('booking.demo_owner.email', 'deployment-owner@example.test');
    config()->set('booking.demo_owner.password', 'deployment-owner-password');
    TenantFixtures::createTenant('studio-oliva');

    $seeder = app(DemoTenantSeeder::class);
    $seeder->run();

    $owner = User::query()->where('email', 'deployment-owner@example.test')->firstOrFail();
    $owner->name = 'Иванов Иван Иванович';
    $owner->password = 'owner-changed-password';
    $owner->password_set_at = now();
    $owner->save();

    $seeder->run();

    $owner->refresh();
    expect($owner->name)->toBe('Иванов Иван Иванович')
        ->and(Hash::check('owner-changed-password', $owner->password))->toBeTrue()
        ->and(Hash::check('deployment-owner-password', $owner->password))->toBeFalse();
});
