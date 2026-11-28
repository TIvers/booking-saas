<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Payment\RefundPaymentAction;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Payout;
use App\Models\Tenant;
use App\Payments\PaymentStateMachine;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

class RefundFrozenBookingPayment implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 48;

    public array $backoff = [60, 300, 900, 1800, 3600];

    public function __construct(
        public readonly int $paymentId,
        public readonly int $tenantId,
    ) {}

    public function retryUntil(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->addDay();
    }

    public function handle(RefundPaymentAction $refundAction): void
    {
        DB::transaction(function () use ($refundAction): void {
            DB::select("select set_config('app.tenant_id', ?, true)", [(string) $this->tenantId]);
            $tenant = Tenant::query()->findOrFail($this->tenantId);
            app()->instance('currentTenant', $tenant);

            if (! $tenant->is_frozen) {
                return;
            }

            $payment = Payment::query()->lockForUpdate()->findOrFail($this->paymentId);

            if (
                $payment->status === PaymentStatus::PaidOut
                || in_array($payment->status, [PaymentStatus::Failed, PaymentStatus::Refunded], true)
                || $payment->provider !== 'yookassa'
                || $payment->refund_pending_cents > 0
            ) {
                return;
            }

            if ($payment->status === PaymentStatus::Pending) {
                $this->release(60);

                return;
            }

            $payout = Payout::query()
                ->where('payment_id', $payment->getKey())
                ->lockForUpdate()
                ->first();

            if ($payout?->status === PayoutStatus::Succeeded) {
                $this->markPaidOut($payment, $payout);

                return;
            }

            if ($payout?->provider_payout_id !== null) {
                $payoutStatus = app(PaymentGateway::class)
                    ->getPayoutStatus($payout);

                if ($payoutStatus['status'] === 'succeeded') {
                    $payout->status = PayoutStatus::Succeeded;
                    $payout->save();
                    $this->markPaidOut($payment, $payout);

                    return;
                }

                if (! in_array($payoutStatus['status'], ['failed', 'canceled'], true)) {
                    $this->release(60);

                    return;
                }

                $payout->status = PayoutStatus::Failed;
                $payout->save();
            }

            $refundAction->execute(
                $payment,
                0,
                null,
                'tenant-freeze-refund-'.$payment->getKey(),
            );
        });
    }

    private function markPaidOut(Payment $payment, Payout $payout): void
    {
        $payment->refresh();

        if ($payment->status === PaymentStatus::Released) {
            app(PaymentStateMachine::class)->assertCanTransition($payment->status, PaymentStatus::PaidOut);
            $payment->status = PaymentStatus::PaidOut;
            $payment->save();
        }

        PaymentEvent::query()->create([
            'payment_id' => $payment->getKey(),
            'provider' => $payment->provider,
            'event_type' => 'tenant_freeze.payout_already_succeeded',
            'metadata' => ['payout_id' => (int) $payout->getKey()],
            'processed_at' => CarbonImmutable::now('UTC'),
        ]);
    }
}
