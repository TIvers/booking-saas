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
        Schema::create('organization_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('author_name', 255);
            $table->unsignedSmallInteger('rating');
            $table->text('body');
            $table->jsonb('images')->default('[]');
            $table->timestampsTz();
            $table->unique(['tenant_id', 'user_id'], 'organization_reviews_author_unique');
            $table->index(['tenant_id', 'created_at'], 'organization_reviews_listing_idx');
        });
        DB::statement(
            'ALTER TABLE organization_reviews ADD CONSTRAINT organization_reviews_rating_check
             CHECK (rating BETWEEN 1 AND 5)'
        );
        DB::statement('ALTER TABLE organization_reviews ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE organization_reviews FORCE ROW LEVEL SECURITY');
        DB::statement(
            "CREATE POLICY tenant_isolation_organization_reviews ON organization_reviews
             USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)
             WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)"
        );

        Schema::create('platform_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('author_name', 255);
            $table->unsignedSmallInteger('rating');
            $table->text('body');
            $table->jsonb('images')->default('[]');
            $table->timestampsTz();
            $table->index('created_at', 'platform_reviews_listing_idx');
        });
        DB::statement(
            'ALTER TABLE platform_reviews ADD CONSTRAINT platform_reviews_rating_check
             CHECK (rating BETWEEN 1 AND 5)'
        );
        DB::statement('ALTER TABLE platform_reviews ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE platform_reviews FORCE ROW LEVEL SECURITY');
        DB::statement(
            'CREATE POLICY platform_reviews_public_read ON platform_reviews
             FOR SELECT USING (true)'
        );
        DB::statement(
            "CREATE POLICY platform_reviews_owner_write ON platform_reviews
             FOR ALL
             USING (user_id = NULLIF(current_setting('app.auth_user_id', true), '')::bigint)
             WITH CHECK (user_id = NULLIF(current_setting('app.auth_user_id', true), '')::bigint)"
        );

        Schema::create('platform_news', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('author_platform_user_id')
                ->constrained('platform_users')
                ->restrictOnDelete();
            $table->string('title', 180);
            $table->text('body');
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
            $table->index(['published_at', 'created_at'], 'platform_news_public_listing_idx');
        });
        DB::statement('ALTER TABLE platform_news ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE platform_news FORCE ROW LEVEL SECURITY');
        DB::statement(
            "CREATE POLICY platform_news_public_read ON platform_news
             FOR SELECT
             USING (
                (published_at IS NOT NULL AND published_at <= NOW())
                OR current_setting('app.platform_access', true) = 'true'
             )"
        );
        DB::statement(
            "CREATE POLICY platform_news_operator_write ON platform_news
             FOR ALL
             USING (current_setting('app.platform_access', true) = 'true')
             WITH CHECK (current_setting('app.platform_access', true) = 'true')"
        );

        DB::statement('DROP POLICY tenant_isolation_users ON users');
        DB::statement(
            "CREATE POLICY tenant_isolation_users ON users
             USING (
                id = NULLIF(current_setting('app.auth_user_id', true), '')::bigint
                OR EXISTS (SELECT 1 FROM memberships WHERE memberships.user_id = users.id)
                OR EXISTS (SELECT 1 FROM bookings WHERE bookings.customer_id = users.id)
                OR EXISTS (SELECT 1 FROM staff WHERE staff.user_id = users.id)
             )
             WITH CHECK (NULLIF(current_setting('app.tenant_id', true), '') IS NOT NULL)"
        );
    }

    public function down(): void
    {
        DB::statement('DROP POLICY IF EXISTS tenant_isolation_users ON users');
        DB::statement(
            "CREATE POLICY tenant_isolation_users ON users
             USING (
                EXISTS (SELECT 1 FROM memberships WHERE memberships.user_id = users.id)
                OR EXISTS (SELECT 1 FROM bookings WHERE bookings.customer_id = users.id)
                OR EXISTS (SELECT 1 FROM staff WHERE staff.user_id = users.id)
             )
             WITH CHECK (NULLIF(current_setting('app.tenant_id', true), '') IS NOT NULL)"
        );

        foreach (['organization_reviews', 'platform_reviews', 'platform_news'] as $table) {
            DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
        }

        Schema::dropIfExists('platform_news');
        Schema::dropIfExists('platform_reviews');
        Schema::dropIfExists('organization_reviews');
    }
};
