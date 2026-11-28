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
        Schema::create('support_message_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('support_message_id')
                ->constrained('support_messages')
                ->cascadeOnDelete();
            $table->string('storage_path');
            $table->string('original_name');
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->timestampsTz();
            $table->index(['tenant_id', 'support_message_id'], 'support_attachments_message_idx');
        });

        DB::statement('ALTER TABLE support_message_attachments ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE support_message_attachments FORCE ROW LEVEL SECURITY');
        DB::statement(
            "CREATE POLICY tenant_and_platform_access_support_message_attachments ON support_message_attachments
             USING (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint
                OR current_setting('app.platform_access', true) = 'true'
             )
             WITH CHECK (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint
                OR current_setting('app.platform_access', true) = 'true'
             )"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE support_message_attachments NO FORCE ROW LEVEL SECURITY');
        DB::statement(
            'DROP POLICY IF EXISTS tenant_and_platform_access_support_message_attachments
             ON support_message_attachments'
        );
        DB::statement('ALTER TABLE support_message_attachments DISABLE ROW LEVEL SECURITY');
        Schema::dropIfExists('support_message_attachments');
    }
};
