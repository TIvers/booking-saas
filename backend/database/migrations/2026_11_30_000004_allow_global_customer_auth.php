<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP POLICY IF EXISTS customer_portal_user_insert ON users');
        DB::statement('DROP POLICY IF EXISTS customer_portal_identity_insert ON user_identities');
        DB::statement('DROP POLICY IF EXISTS tenant_isolation_email_verification_challenges ON email_verification_challenges');
        DB::statement(
            "CREATE POLICY customer_portal_user_insert ON users
             FOR INSERT
             WITH CHECK (
                current_setting('app.customer_portal', true) = 'true'
                AND account_type = 'customer'
             )"
        );
        DB::statement(
            "CREATE POLICY customer_portal_identity_insert ON user_identities
             FOR INSERT
             WITH CHECK (
                current_setting('app.customer_portal', true) = 'true'
                AND EXISTS (
                    SELECT 1 FROM users
                    WHERE users.id = user_identities.user_id
                      AND users.account_type = 'customer'
                )
             )"
        );
        DB::statement('ALTER TABLE email_verification_challenges ALTER COLUMN tenant_id DROP NOT NULL');
        DB::statement('DROP POLICY IF EXISTS tenant_isolation_email_verification_challenges ON email_verification_challenges');
        DB::statement(
            "CREATE POLICY tenant_isolation_email_verification_challenges
             ON email_verification_challenges
             USING (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint
                OR (
                    tenant_id IS NULL
                    AND current_setting('app.customer_portal', true) = 'true'
                )
             )
             WITH CHECK (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint
                OR (
                    tenant_id IS NULL
                    AND current_setting('app.customer_portal', true) = 'true'
                )
             )"
        );
    }

    public function down(): void
    {
        DB::statement('DROP POLICY IF EXISTS customer_portal_identity_insert ON user_identities');
        DB::statement('DROP POLICY IF EXISTS customer_portal_user_insert ON users');
        DB::statement("SELECT set_config('app.tenant_id', '', true)");
        DB::statement("SELECT set_config('app.customer_portal', 'true', true)");
        DB::statement('DELETE FROM email_verification_challenges WHERE tenant_id IS NULL');
        DB::statement('ALTER TABLE email_verification_challenges ALTER COLUMN tenant_id SET NOT NULL');
        DB::statement('DROP POLICY IF EXISTS tenant_isolation_email_verification_challenges ON email_verification_challenges');
        DB::statement(
            "CREATE POLICY tenant_isolation_email_verification_challenges
             ON email_verification_challenges
             USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)
             WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)"
        );
    }
};
