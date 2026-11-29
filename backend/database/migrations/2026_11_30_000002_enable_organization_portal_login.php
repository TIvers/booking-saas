<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "CREATE POLICY organization_portal_user_lookup ON users
             FOR SELECT
             USING (
                current_setting('app.organization_portal', true) = 'true'
                AND account_type = 'organization'
             )"
        );
        DB::statement(
            "CREATE POLICY organization_portal_membership_lookup ON memberships
             FOR SELECT
             USING (
                current_setting('app.organization_portal', true) = 'true'
                AND user_id = NULLIF(current_setting('app.auth_user_id', true), '')::bigint
             )"
        );
        DB::statement(
            "CREATE POLICY organization_portal_membership_username_lookup ON memberships
             FOR SELECT
             USING (
                current_setting('app.organization_portal', true) = 'true'
                AND username IS NOT NULL
                AND LOWER(username) = current_setting('app.organization_portal_login', true)
             )"
        );
        DB::statement(
            "CREATE POLICY organization_portal_reset_lookup ON memberships
             FOR SELECT
             USING (
                current_setting('app.organization_portal', true) = 'true'
                AND role IN ('owner', 'manager')
                AND EXISTS (
                    SELECT 1 FROM users
                    WHERE users.id = memberships.user_id
                      AND users.account_type = 'organization'
                      AND users.email_verification_pending = false
                      AND users.email_verified_at IS NOT NULL
                )
             )"
        );
    }

    public function down(): void
    {
        DB::statement('DROP POLICY IF EXISTS organization_portal_membership_lookup ON memberships');
        DB::statement('DROP POLICY IF EXISTS organization_portal_membership_username_lookup ON memberships');
        DB::statement('DROP POLICY IF EXISTS organization_portal_reset_lookup ON memberships');
        DB::statement('DROP POLICY IF EXISTS organization_portal_user_lookup ON users');
    }
};
