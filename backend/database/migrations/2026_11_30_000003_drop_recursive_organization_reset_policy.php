<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'DROP POLICY IF EXISTS organization_portal_reset_lookup ON memberships'
        );
    }

    public function down(): void
    {
        // The recursive policy must not be recreated.
    }
};
