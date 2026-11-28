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
        Schema::create('password_reset_challenges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('account_type', 16);
            $table->string('token_hash', 64);
            $table->timestampTz('expires_at');
            $table->timestampTz('consumed_at')->nullable();
            $table->timestampsTz();
            $table->index(['tenant_id', 'user_id', 'consumed_at'], 'password_reset_user_idx');
        });

        DB::statement(
            "ALTER TABLE password_reset_challenges
             ADD CONSTRAINT password_reset_account_type_check
             CHECK (account_type IN ('customer', 'organization'))"
        );
        DB::statement('ALTER TABLE password_reset_challenges ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE password_reset_challenges FORCE ROW LEVEL SECURITY');
        DB::statement(
            "CREATE POLICY tenant_isolation_password_reset_challenges
             ON password_reset_challenges
             USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)
             WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE password_reset_challenges NO FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS tenant_isolation_password_reset_challenges ON password_reset_challenges');
        DB::statement('ALTER TABLE password_reset_challenges DISABLE ROW LEVEL SECURITY');
        Schema::dropIfExists('password_reset_challenges');
    }
};
