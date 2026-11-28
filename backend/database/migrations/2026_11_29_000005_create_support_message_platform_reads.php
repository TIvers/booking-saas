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
        Schema::create('support_message_platform_reads', function (Blueprint $table): void {
            $table->foreignId('support_message_id')
                ->constrained('support_messages')
                ->cascadeOnDelete();
            $table->foreignId('platform_user_id')
                ->constrained('platform_users')
                ->cascadeOnDelete();
            $table->timestampTz('read_at')->useCurrent();
            $table->primary(['support_message_id', 'platform_user_id']);
        });

        DB::statement('ALTER TABLE support_message_platform_reads ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE support_message_platform_reads FORCE ROW LEVEL SECURITY');
        DB::statement(
            "CREATE POLICY platform_access_support_message_platform_reads ON support_message_platform_reads
             USING (current_setting('app.platform_access', true) = 'true')
             WITH CHECK (current_setting('app.platform_access', true) = 'true')"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE support_message_platform_reads NO FORCE ROW LEVEL SECURITY');
        DB::statement(
            'DROP POLICY IF EXISTS platform_access_support_message_platform_reads
             ON support_message_platform_reads'
        );
        DB::statement('ALTER TABLE support_message_platform_reads DISABLE ROW LEVEL SECURITY');
        Schema::dropIfExists('support_message_platform_reads');
    }
};
