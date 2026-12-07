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
        Schema::table('memberships', function (Blueprint $table): void {
            $table->boolean('browser_toasts_enabled')->default(false);
            $table->boolean('telegram_notifications_enabled')->default(false);
        });

        Schema::table('user_notifications', function (Blueprint $table): void {
            $table->timestampTz('read_at')->nullable();
            $table->index(
                ['tenant_id', 'user_id', 'read_at', 'created_at'],
                'user_notifications_unread_idx',
            );
        });

        DB::table('user_notifications')
            ->whereNull('read_at')
            ->update(['read_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('user_notifications', function (Blueprint $table): void {
            $table->dropIndex('user_notifications_unread_idx');
            $table->dropColumn('read_at');
        });

        Schema::table('memberships', function (Blueprint $table): void {
            $table->dropColumn(['browser_toasts_enabled', 'telegram_notifications_enabled']);
        });
    }
};
