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
        Schema::create('platform_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role', 20);
            $table->foreignId('created_by')->nullable()->constrained('platform_users')->nullOnDelete();
            $table->timestampTz('disabled_at')->nullable();
            $table->rememberToken();
            $table->timestampsTz();
        });
        DB::statement(
            "ALTER TABLE platform_users ADD CONSTRAINT platform_users_role_check
             CHECK (role IN ('superuser', 'operator'))"
        );

        Schema::create('platform_impersonations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('platform_user_id')->constrained('platform_users')->restrictOnDelete();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('owner_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('started_at');
            $table->timestampTz('ended_at')->nullable();
            $table->timestampsTz();
            $table->index(['platform_user_id', 'started_at']);
        });

        Schema::table('tenants', function (Blueprint $table): void {
            $table->boolean('is_frozen')->default(false);
            $table->timestampTz('frozen_at')->nullable();
            $table->text('freeze_reason')->nullable();
            $table->foreignId('frozen_by_platform_user_id')
                ->nullable()
                ->constrained('platform_users')
                ->nullOnDelete();
            $table->timestampTz('archived_at')->nullable();
        });
        DB::statement('CREATE INDEX tenants_frozen_idx ON tenants (is_frozen)');

        DB::statement('ALTER TABLE bookings DROP CONSTRAINT bookings_status_check');
        DB::statement(
            "ALTER TABLE bookings ADD CONSTRAINT bookings_status_check
             CHECK (status IN ('pending', 'confirmed', 'completed', 'cancelled', 'no_show', 'frozen'))"
        );

        Schema::table('disputes', function (Blueprint $table): void {
            $table->foreignId('decided_by_platform_user_id')
                ->nullable()
                ->constrained('platform_users')
                ->nullOnDelete();
        });
        Schema::table('payment_events', function (Blueprint $table): void {
            $table->foreignId('actor_platform_user_id')
                ->nullable()
                ->constrained('platform_users')
                ->nullOnDelete();
        });

        Schema::create('user_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained()->nullOnDelete();
            $table->text('message');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['tenant_id', 'user_id', 'created_at'], 'user_notifications_inbox_idx');
        });

        Schema::create('support_tickets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('kind', 24)->default('request');
            $table->string('requester_type', 20);
            $table->foreignId('requester_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('linked_dispute_id')->nullable()->constrained('disputes')->nullOnDelete();
            $table->foreignId('source_ticket_id')->nullable()->constrained('support_tickets')->nullOnDelete();
            $table->string('topic', 40);
            $table->string('subject', 180);
            $table->string('status', 20)->default('open');
            $table->foreignId('assigned_platform_user_id')
                ->nullable()
                ->constrained('platform_users')
                ->nullOnDelete();
            $table->text('resolution')->nullable();
            $table->foreignId('resolved_by_platform_user_id')
                ->nullable()
                ->constrained('platform_users')
                ->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();
            $table->index(['tenant_id', 'status', 'created_at'], 'support_tickets_queue_idx');
            $table->index(['tenant_id', 'requester_user_id', 'created_at'], 'support_tickets_requester_idx');
        });
        DB::statement(
            "ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_kind_check
             CHECK (kind IN ('request', 'owner_chat', 'payment_dispute'))"
        );
        DB::statement(
            "ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_requester_type_check
             CHECK (requester_type IN ('customer', 'organization'))"
        );
        DB::statement(
            "ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_status_check
             CHECK (status IN ('open', 'assigned', 'resolved', 'closed'))"
        );
        DB::statement(
            "CREATE UNIQUE INDEX support_tickets_owner_chat_source_unique
             ON support_tickets (source_ticket_id)
             WHERE kind = 'owner_chat' AND source_ticket_id IS NOT NULL"
        );

        Schema::create('support_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->string('sender_type', 20);
            $table->foreignId('sender_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sender_platform_user_id')
                ->nullable()
                ->constrained('platform_users')
                ->nullOnDelete();
            $table->text('body');
            $table->timestampsTz();
            $table->index(['tenant_id', 'ticket_id', 'created_at'], 'support_messages_thread_idx');
        });
        DB::statement(
            "ALTER TABLE support_messages ADD CONSTRAINT support_messages_sender_check
             CHECK (
                (sender_type = 'user' AND sender_user_id IS NOT NULL AND sender_platform_user_id IS NULL)
                OR
                (sender_type = 'platform_user' AND sender_platform_user_id IS NOT NULL AND sender_user_id IS NULL)
             )"
        );

        DB::statement('ALTER TABLE user_notifications ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE user_notifications FORCE ROW LEVEL SECURITY');
        DB::statement(
            "CREATE POLICY tenant_isolation_user_notifications ON user_notifications
             USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)
             WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)"
        );

        foreach (['support_tickets', 'support_messages'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement(
                "CREATE POLICY tenant_and_platform_access_{$table} ON {$table}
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

        DB::statement('ALTER TABLE platform_impersonations ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE platform_impersonations FORCE ROW LEVEL SECURITY');
        DB::statement(
            "CREATE POLICY platform_only_impersonation_audit ON platform_impersonations
             USING (current_setting('app.platform_access', true) = 'true')
             WITH CHECK (current_setting('app.platform_access', true) = 'true')"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE platform_impersonations NO FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS platform_only_impersonation_audit ON platform_impersonations');
        DB::statement('ALTER TABLE platform_impersonations DISABLE ROW LEVEL SECURITY');

        foreach (['support_tickets', 'support_messages', 'user_notifications'] as $table) {
            DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
            DB::statement("DROP POLICY IF EXISTS tenant_and_platform_access_{$table} ON {$table}");
            DB::statement("DROP POLICY IF EXISTS tenant_isolation_user_notifications ON {$table}");
            DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
        }

        Schema::dropIfExists('support_messages');
        DB::statement('DROP INDEX IF EXISTS support_tickets_owner_chat_source_unique');
        Schema::dropIfExists('support_tickets');
        Schema::dropIfExists('user_notifications');
        Schema::dropIfExists('platform_impersonations');

        DB::statement('DROP INDEX IF EXISTS tenants_frozen_idx');
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropForeign(['frozen_by_platform_user_id']);
            $table->dropColumn([
                'is_frozen',
                'frozen_at',
                'freeze_reason',
                'frozen_by_platform_user_id',
                'archived_at',
            ]);
        });

        DB::statement('ALTER TABLE bookings NO FORCE ROW LEVEL SECURITY');
        // Keep frozen reservations non-bookable when rolling back the frozen status.
        DB::table('bookings')
            ->where('status', 'frozen')
            ->update(['status' => 'cancelled']);
        DB::statement('ALTER TABLE bookings FORCE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE bookings DROP CONSTRAINT bookings_status_check');
        DB::statement(
            "ALTER TABLE bookings ADD CONSTRAINT bookings_status_check
             CHECK (status IN ('pending', 'confirmed', 'completed', 'cancelled', 'no_show'))"
        );
        Schema::table('disputes', function (Blueprint $table): void {
            $table->dropForeign(['decided_by_platform_user_id']);
            $table->dropColumn('decided_by_platform_user_id');
        });
        Schema::table('payment_events', function (Blueprint $table): void {
            $table->dropForeign(['actor_platform_user_id']);
            $table->dropColumn('actor_platform_user_id');
        });
        Schema::dropIfExists('platform_users');
    }
};
