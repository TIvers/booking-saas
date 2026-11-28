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
        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignId('payment_account_id')->nullable()->after('booking_id');
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->string('deal_id', 50)->nullable()->index();
            $table->unsignedBigInteger('platform_fee_cents')->default(0);
            $table->unsignedBigInteger('refunded_cents')->default(0);
            $table->unsignedBigInteger('refund_pending_cents')->default(0);
            $table->timestampTz('hold_until')->nullable();
            $table->timestampTz('released_at')->nullable();
            $table->unique(['id', 'tenant_id'], 'payments_id_tenant_unique');
        });

        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_status_check');
        DB::statement(
            "ALTER TABLE payments ADD CONSTRAINT payments_status_check
             CHECK (status IN ('pending', 'succeeded', 'failed', 'held', 'disputed', 'released', 'paid_out', 'refunded'))"
        );
        DB::statement(
            'ALTER TABLE payments ADD CONSTRAINT payments_platform_fee_check
             CHECK (platform_fee_cents >= 0 AND platform_fee_cents <= amount_cents)'
        );
        DB::statement(
            'ALTER TABLE payments ADD CONSTRAINT payments_refunded_check
             CHECK (refunded_cents >= 0 AND refunded_cents <= amount_cents)'
        );
        DB::statement(
            'ALTER TABLE payments ADD CONSTRAINT payments_refund_pending_check
             CHECK (refund_pending_cents >= 0 AND refunded_cents + refund_pending_cents <= amount_cents)'
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_platform_fee_check');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_refunded_check');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_refund_pending_check');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_status_check');
        DB::statement('ALTER TABLE payments NO FORCE ROW LEVEL SECURITY');
        // The legacy schema represents escrow states only as successful payments.
        DB::table('payments')
            ->whereIn('status', ['held', 'disputed', 'released', 'paid_out'])
            ->update(['status' => 'succeeded']);
        DB::statement('ALTER TABLE payments FORCE ROW LEVEL SECURITY');
        DB::statement(
            "ALTER TABLE payments ADD CONSTRAINT payments_status_check
             CHECK (status IN ('pending', 'succeeded', 'failed', 'refunded'))"
        );

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropUnique('payments_idempotency_key_unique');
            $table->dropUnique('payments_id_tenant_unique');
            $table->dropIndex(['deal_id']);
            $table->dropColumn([
                'payment_account_id',
                'idempotency_key',
                'deal_id',
                'platform_fee_cents',
                'refunded_cents',
                'refund_pending_cents',
                'hold_until',
                'released_at',
            ]);
        });
    }
};
