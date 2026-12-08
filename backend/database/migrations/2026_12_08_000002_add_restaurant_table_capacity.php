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
        Schema::table('resources', function (Blueprint $table): void {
            $table->unsignedSmallInteger('capacity')->nullable();
        });

        Schema::table('bookings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('guest_count')->nullable();
        });

        DB::statement(
            'ALTER TABLE resources ADD CONSTRAINT resources_capacity_positive_check
             CHECK (capacity IS NULL OR capacity > 0)'
        );
        DB::statement(
            'ALTER TABLE bookings ADD CONSTRAINT bookings_guest_count_positive_check
             CHECK (guest_count IS NULL OR guest_count > 0)'
        );
    }

    public function down(): void
    {
        if (
            DB::table('resources')->whereNotNull('capacity')->exists()
            || DB::table('bookings')->whereNotNull('guest_count')->exists()
        ) {
            throw new RuntimeException('Restaurant table capacities and guest counts must be removed before rolling back their schema.');
        }

        DB::statement('ALTER TABLE resources DROP CONSTRAINT resources_capacity_positive_check');
        DB::statement('ALTER TABLE bookings DROP CONSTRAINT bookings_guest_count_positive_check');

        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropColumn('guest_count');
        });

        Schema::table('resources', function (Blueprint $table): void {
            $table->dropColumn('capacity');
        });
    }
};
