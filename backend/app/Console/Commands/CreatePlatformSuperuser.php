<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PlatformRole;
use App\Models\PlatformUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class CreatePlatformSuperuser extends Command
{
    protected $signature = 'platform:create-superuser {email} {name}';

    protected $description = 'Create the initial platform superuser';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('A valid email address is required.');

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
            'email' => $email,
            'password' => Hash::make($password),
            'role' => PlatformRole::Superuser,
        ]);

        $this->info('Platform superuser created.');

        return self::SUCCESS;
    }
}
