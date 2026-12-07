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
        Schema::create('resources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('hourly_rate_cents');
            $table->unsignedBigInteger('deposit_cents')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->index(['tenant_id', 'location_id', 'is_active']);
            $table->unique(['tenant_id', 'id'], 'resources_tenant_id_id_unique');
        });

        Schema::table('bookings', function (Blueprint $table): void {
            $table->unsignedBigInteger('resource_id')->nullable();
            $table->unsignedBigInteger('price_cents')->nullable();
            $table->unsignedBigInteger('deposit_cents')->nullable();
            $table->index('resource_id');
        });
        DB::statement(
            'ALTER TABLE bookings ADD CONSTRAINT bookings_tenant_resource_fk
             FOREIGN KEY (tenant_id, resource_id) REFERENCES resources (tenant_id, id) ON DELETE RESTRICT'
        );

        DB::statement('ALTER TABLE bookings ALTER COLUMN staff_id DROP NOT NULL');
        DB::statement('ALTER TABLE bookings ALTER COLUMN service_id DROP NOT NULL');
        DB::statement('ALTER TABLE bookings DROP CONSTRAINT bookings_no_overlap');
        DB::statement(
            'ALTER TABLE bookings ADD CONSTRAINT bookings_booking_mode_check
             CHECK (
                 (resource_id IS NOT NULL AND staff_id IS NULL AND service_id IS NULL)
                 OR
                 (resource_id IS NULL AND staff_id IS NOT NULL AND service_id IS NOT NULL)
             )'
        );
        DB::statement(
            "ALTER TABLE bookings ADD CONSTRAINT bookings_no_overlap
             EXCLUDE USING gist (
                 staff_id WITH =,
                 tstzrange(starts_at, ends_at, '[)') WITH &&
             )
             WHERE (staff_id IS NOT NULL AND status IN ('pending', 'confirmed'))"
        );
        DB::statement(
            "ALTER TABLE bookings ADD CONSTRAINT bookings_resource_no_overlap
             EXCLUDE USING gist (
                 resource_id WITH =,
                 tstzrange(starts_at, ends_at, '[)') WITH &&
             )
             WHERE (resource_id IS NOT NULL AND status IN ('pending', 'confirmed'))"
        );

        DB::statement('ALTER TABLE resources ENABLE ROW LEVEL SECURITY');
        DB::statement(
            "CREATE POLICY tenant_isolation_resources ON resources
             USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)
             WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)"
        );
        DB::statement('ALTER TABLE resources FORCE ROW LEVEL SECURITY');
    }

    public function down(): void
    {
        if (DB::table('bookings')->whereNotNull('resource_id')->exists()) {
            throw new RuntimeException('Resource bookings must be removed before rolling back their schema.');
        }

        DB::statement('ALTER TABLE resources NO FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS tenant_isolation_resources ON resources');
        DB::statement('ALTER TABLE resources DISABLE ROW LEVEL SECURITY');

        DB::statement('ALTER TABLE bookings DROP CONSTRAINT bookings_resource_no_overlap');
        DB::statement('ALTER TABLE bookings DROP CONSTRAINT bookings_booking_mode_check');
        DB::statement('ALTER TABLE bookings DROP CONSTRAINT bookings_tenant_resource_fk');
        DB::statement('ALTER TABLE bookings DROP CONSTRAINT bookings_no_overlap');

        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropIndex(['resource_id']);
            $table->dropColumn(['resource_id', 'price_cents', 'deposit_cents']);
        });

        DB::statement('ALTER TABLE bookings ALTER COLUMN staff_id SET NOT NULL');
        DB::statement('ALTER TABLE bookings ALTER COLUMN service_id SET NOT NULL');
        DB::statement(
            "ALTER TABLE bookings ADD CONSTRAINT bookings_no_overlap
             EXCLUDE USING gist (
                 staff_id WITH =,
                 tstzrange(starts_at, ends_at, '[)') WITH &&
             )
             WHERE (status IN ('pending', 'confirmed'))"
        );

        Schema::dropIfExists('resources');
    }
};
