<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_users', function (Blueprint $table): void {
            $table->string('username', 32)->nullable()->unique();
        });

        DB::statement("UPDATE platform_users SET username = 'platform-' || id WHERE username IS NULL");
        DB::statement('ALTER TABLE platform_users ALTER COLUMN username SET NOT NULL');
        DB::statement('ALTER TABLE platform_users ALTER COLUMN email DROP NOT NULL');
    }

    public function down(): void
    {
        DB::statement(
            "UPDATE platform_users SET email = username || '@internal.invalid' WHERE email IS NULL"
        );
        DB::statement('ALTER TABLE platform_users ALTER COLUMN email SET NOT NULL');

        Schema::table('platform_users', function (Blueprint $table): void {
            $table->dropUnique('platform_users_username_unique');
            $table->dropColumn('username');
        });
    }
};
