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
