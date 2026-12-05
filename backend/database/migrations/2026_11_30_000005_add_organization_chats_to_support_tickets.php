<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE support_tickets DROP CONSTRAINT support_tickets_kind_check');
        DB::statement(
            "ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_kind_check
             CHECK (kind IN ('request', 'owner_chat', 'payment_dispute', 'organization_chat'))"
        );

        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->foreignId('assigned_tenant_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->unsignedBigInteger('tenant_chat_last_read_message_id')->nullable();
        });

        DB::statement(
            "CREATE UNIQUE INDEX support_tickets_organization_chat_unique
             ON support_tickets (tenant_id, requester_user_id)
             WHERE kind = 'organization_chat'"
        );
    }

    public function down(): void
    {
        DB::select("select set_config('app.platform_access', 'true', true)");
        $chatIds = DB::table('support_tickets')
            ->where('kind', 'organization_chat')
            ->pluck('id');
        if ($chatIds->isNotEmpty()) {
            $messageIds = DB::table('support_messages')
                ->whereIn('ticket_id', $chatIds)
                ->pluck('id');
            $attachmentPaths = DB::table('support_message_attachments')
                ->whereIn('support_message_id', $messageIds)
                ->pluck('storage_path');
            if (
                $attachmentPaths->isNotEmpty()
                && ! Storage::disk('local')->delete($attachmentPaths->all())
            ) {
                throw new RuntimeException('Failed to remove organization chat attachments during rollback.');
            }

            DB::table('support_tickets')->whereIn('id', $chatIds)->delete();
        }

        DB::statement('DROP INDEX IF EXISTS support_tickets_organization_chat_unique');
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('assigned_tenant_user_id');
            $table->dropColumn('tenant_chat_last_read_message_id');
        });

        DB::statement('ALTER TABLE support_tickets DROP CONSTRAINT support_tickets_kind_check');
        DB::statement(
            "ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_kind_check
             CHECK (kind IN ('request', 'owner_chat', 'payment_dispute'))"
        );
    }
};
