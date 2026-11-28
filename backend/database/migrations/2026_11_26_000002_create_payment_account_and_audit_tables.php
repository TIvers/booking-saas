<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'payment_accounts',
        'payouts',
        'disputes',
        'payment_events',
    ];

    public function up(): void
    {
        Schema::create('payment_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('legal_entity_type', 30);
            $table->text('recipient_id')->nullable();
            $table->text('payout_token')->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('rejection_reason')->nullable();
            $table->timestampsTz();
            $table->unique(['id', 'tenant_id'], 'payment_accounts_id_tenant_unique');
            $table->unique('tenant_id');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->foreign(['payment_account_id', 'tenant_id'], 'payments_account_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('payment_accounts')
                ->restrictOnDelete();
        });

        Schema::create('payouts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('payment_account_id');
            $table->unsignedBigInteger('amount_cents');
            $table->text('recipient_id')->nullable();
            $table->string('provider_payout_id')->nullable()->unique();
            $table->string('idempotency_key', 64)->unique();
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->timestampTz('next_retry_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampsTz();
            $table->foreign(['payment_id', 'tenant_id'], 'payouts_payment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('payments')
                ->restrictOnDelete();
            $table->foreign(['payment_account_id', 'tenant_id'], 'payouts_account_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('payment_accounts')
                ->restrictOnDelete();
            $table->index(['tenant_id', 'status']);
            $table->unique('payment_id');
        });

        Schema::create('disputes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('payment_id');
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->string('status', 20)->default('open');
            $table->string('decision', 20)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();
            $table->foreign(['payment_id', 'tenant_id'], 'disputes_payment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('payments')
                ->restrictOnDelete();
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('payment_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->string('provider', 30)->nullable();
            $table->string('provider_event_id', 255)->nullable();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->string('event_type', 100);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();
            $table->foreign(['payment_id', 'tenant_id'], 'payment_events_payment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('payments')
                ->restrictOnDelete();
            $table->unique(['provider', 'provider_event_id'], 'payment_events_provider_event_unique');
            $table->index(['tenant_id', 'created_at']);
        });

        DB::statement(
            "ALTER TABLE payment_accounts ADD CONSTRAINT payment_accounts_status_check
             CHECK (status IN ('pending', 'active', 'rejected'))"
        );
        DB::statement(
            "ALTER TABLE payouts ADD CONSTRAINT payouts_status_check
             CHECK (status IN ('pending', 'succeeded', 'failed'))"
        );
        DB::statement(
            'ALTER TABLE payouts ADD CONSTRAINT payouts_amount_check CHECK (amount_cents > 0)'
        );
        DB::statement(
            "ALTER TABLE disputes ADD CONSTRAINT disputes_status_check
             CHECK (status IN ('open', 'resolved'))"
        );
        DB::statement(
            "ALTER TABLE disputes ADD CONSTRAINT disputes_decision_check
             CHECK (decision IS NULL OR decision IN ('refund', 'payout'))"
        );

        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement(
                "CREATE POLICY tenant_isolation_{$table} ON {$table}
                 USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)
                 WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)"
            );
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
            DB::statement("DROP POLICY IF EXISTS tenant_isolation_{$table} ON {$table}");
            DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
        }

        Schema::dropIfExists('payment_events');
        Schema::dropIfExists('disputes');
        Schema::dropIfExists('payouts');

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropForeign('payments_account_tenant_fk');
        });

        Schema::dropIfExists('payment_accounts');
    }
};
