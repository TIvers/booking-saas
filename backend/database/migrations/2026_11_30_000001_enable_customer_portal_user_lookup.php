<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "CREATE POLICY customer_portal_user_lookup ON users
             FOR SELECT
             USING (
                current_setting('app.customer_portal', true) = 'true'
                AND account_type = 'customer'
             )"
        );
        DB::statement(
            "CREATE POLICY customer_portal_user_update ON users
             FOR UPDATE
             USING (
                current_setting('app.customer_portal', true) = 'true'
                AND id = NULLIF(current_setting('app.auth_user_id', true), '')::bigint
                AND account_type = 'customer'
             )
             WITH CHECK (
                current_setting('app.customer_portal', true) = 'true'
                AND id = NULLIF(current_setting('app.auth_user_id', true), '')::bigint
                AND account_type = 'customer'
             )"
        );
        DB::statement(
            "CREATE POLICY customer_portal_booking_read ON bookings
             FOR SELECT
             USING (
                current_setting('app.customer_portal', true) = 'true'
                AND customer_id = NULLIF(current_setting('app.auth_user_id', true), '')::bigint
             )"
        );
    }

    public function down(): void
    {
        DB::statement('DROP POLICY IF EXISTS customer_portal_booking_read ON bookings');
        DB::statement('DROP POLICY IF EXISTS customer_portal_user_update ON users');
        DB::statement('DROP POLICY IF EXISTS customer_portal_user_lookup ON users');
    }
};
