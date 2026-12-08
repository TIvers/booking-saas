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
            $table->unsignedSmallInteger('layout_column')->nullable();
            $table->unsignedSmallInteger('layout_row')->nullable();
            $table->string('table_shape', 16)->nullable();
            $table->unique(
                ['location_id', 'layout_column', 'layout_row'],
                'resources_layout_position_unique',
            );
        });

        DB::statement(
            'ALTER TABLE resources ADD CONSTRAINT resources_layout_coordinates_check
             CHECK (
                 (layout_column IS NULL AND layout_row IS NULL)
                 OR
                 (
                     layout_column IS NOT NULL AND layout_row IS NOT NULL
                     AND layout_column BETWEEN 0 AND 7 AND layout_row BETWEEN 0 AND 100
                 )
             )'
        );
        DB::statement(
            "ALTER TABLE resources ADD CONSTRAINT resources_table_shape_check
             CHECK (table_shape IS NULL OR table_shape IN ('round', 'rectangle'))"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE resources DROP CONSTRAINT resources_table_shape_check');
        DB::statement('ALTER TABLE resources DROP CONSTRAINT resources_layout_coordinates_check');

        Schema::table('resources', function (Blueprint $table): void {
            $table->dropUnique('resources_layout_position_unique');
            $table->dropColumn(['layout_column', 'layout_row', 'table_shape']);
        });
    }
};
