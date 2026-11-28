<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PlatformRole;
use App\Models\PlatformUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class CreatePlatformSuperuser extends Command
{
    protected $signature = 'platform:create-superuser {username} {name}';

    protected $description = 'Create the initial platform superuser';

    public function handle(): int
    {
        $username = mb_strtolower(trim((string) $this->argument('username')));

        if (preg_match('/^[a-z0-9][a-z0-9._-]{2,31}$/D', $username) !== 1) {
            $this->error('Username must be 3-32 characters: lowercase letters, numbers, dots, underscores or hyphens.');

            return self::FAILURE;
        }

        if (PlatformUser::query()->where('username', $username)->exists()) {
            $this->error('That platform username is already in use.');

            return self::FAILURE;
        }

        if (PlatformUser::query()->where('role', PlatformRole::Superuser->value)->exists()) {
            $this->error('A platform superuser already exists.');

            return self::FAILURE;
        }

        $password = $this->secret('Password (minimum 12 characters)');

        if (! is_string($password) || mb_strlen($password) < 12) {
            $this->error('Password must contain at least 12 characters.');

            return self::FAILURE;
        }

        if ($password !== $this->secret('Confirm password')) {
            $this->error('The passwords do not match.');

            return self::FAILURE;
        }

        PlatformUser::query()->create([
            'name' => (string) $this->argument('name'),
            'username' => $username,
            'email' => null,
            'password' => Hash::make($password),
            'role' => PlatformRole::Superuser,
        ]);

        $this->info('Platform superuser created.');

        return self::SUCCESS;
    }
}
