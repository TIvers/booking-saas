<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReleaseEligiblePayments implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(): void
    {
        if (config('payments.driver') !== 'yookassa') {
            return;
        }

        $now = CarbonImmutable::now('UTC');
        $tenantIds = Payment::query()
            ->withoutGlobalScopes()
            ->where('status', PaymentStatus::Held->value)
            ->distinct()
            ->pluck('tenant_id');

        foreach ($tenantIds as $tenantId) {
            DB::select("select set_config('app.tenant_id', ?, true)", [(string) $tenantId]);
            app()->instance('currentTenant', Tenant::query()->withoutGlobalScopes()->findOrFail($tenantId));

            foreach (Payment::query()
                ->where('status', PaymentStatus::Held->value)
                ->whereHas('paymentAccount.tenant', fn ($query) => $query
                    ->where('is_frozen', false)
                    ->whereNull('archived_at'))
                ->whereHas('booking', fn ($query) => $query
                    ->where('ends_at', '<=', $now->subHours((int) config('payments.hold_hours'))))
                ->whereDoesntHave('disputes', fn ($query) => $query->where('status', 'open'))
                ->cursor() as $payment) {
                DB::transaction(function () use ($payment): void {
                    $payment = Payment::query()->lockForUpdate()->findOrFail($payment->getKey());

                    if ($payment->status !== PaymentStatus::Held) {
                        return;
                    }

                    $payment->status = PaymentStatus::Released;
                    $payment->released_at = CarbonImmutable::now('UTC');
                    $payment->save();

                    $payout = Payout::query()->firstOrCreate(
                        ['payment_id' => $payment->getKey()],
                        [
                            'payment_account_id' => $payment->payment_account_id,
                            'amount_cents' => $payment->amount_cents - $payment->platform_fee_cents,
                            'recipient_id' => $payment->paymentAccount->recipient_id,
                            'idempotency_key' => 'payout-'.$payment->getKey().'-'.Str::uuid(),
                            'status' => PayoutStatus::Pending,
                        ],
                    );

                    ProcessPaymentPayout::dispatch((int) $payout->getKey())->afterCommit();
                });
            }
        }
    }
}
