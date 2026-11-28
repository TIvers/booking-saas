<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Payment\HandleYooKassaWebhookAction;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\PayoutStatus;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

class ReconcileYooKassaPayments implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public array $backoff = [300, 900];

    public function handle(PaymentGateway $gateway): void
    {
        if (config('payments.driver') !== 'yookassa') {
            return;
        }

        $tenantIds = Payment::query()
            ->withoutGlobalScopes()
            ->whereNotNull('provider_payment_id')
            ->distinct()
            ->pluck('tenant_id');

        foreach ($tenantIds as $tenantId) {
            app()->instance('currentTenant', Tenant::query()->withoutGlobalScopes()->findOrFail($tenantId));
            DB::select(
                "select set_config('app.tenant_id', ?, true)",
                [(string) $tenantId],
            );

            foreach (Payment::query()->whereNotNull('provider_payment_id')->cursor() as $payment) {
                $remote = $gateway->getPaymentStatus($payment);
                $event = [
                    'event_id' => 'reconcile-payment-'.$payment->provider_payment_id.'-'.$remote['status'],
                    'event_type' => 'payment.reconciliation',
                    'object_id' => $payment->provider_payment_id,
                    'object_type' => 'payment',
                ];
                app(HandleYooKassaWebhookAction::class)->execute($event, [
                    'status' => $remote['status'],
                    'metadata' => [
                        'payment_id' => (string) $payment->getKey(),
                        'tenant_id' => (string) $tenantId,
                    ],
                    'payment_id' => $payment->provider_payment_id,
                    'amount_cents' => null,
                ]);
            }

            foreach (Payout::query()->whereNotNull('provider_payout_id')->cursor() as $payout) {
                $remote = $gateway->getPayoutStatus($payout);
                $status = $remote['status'];

                if ($status === 'succeeded') {
                    $payout->status = PayoutStatus::Succeeded;
                    $payout->save();
                } elseif (in_array($status, ['failed', 'canceled'], true)) {
                    $payout->status = PayoutStatus::Failed;
                    $payout->save();
                }
            }
        }
    }
}
