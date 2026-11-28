<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\Payments\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\PaymentEvent;
use App\Models\Payout;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class ProcessPaymentPayout implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 8;

    public array $backoff = [60, 300, 900, 3600, 7200, 14400, 28800];

    public function __construct(public int $payoutId) {}

    public function handle(PaymentGateway $gateway): void
    {
        DB::transaction(function () use ($gateway): void {
            $tenantId = Payout::query()
                ->withoutGlobalScopes()
                ->whereKey($this->payoutId)
                ->value('tenant_id');

            if ($tenantId === null) {
                return;
            }

            DB::select("select set_config('app.tenant_id', ?, true)", [(string) $tenantId]);
            app()->instance('currentTenant', Tenant::query()->withoutGlobalScopes()->findOrFail($tenantId));
            $tenant = app('currentTenant');

            if ($tenant->is_frozen || $tenant->archived_at !== null) {
                return;
            }

            $payout = Payout::query()
                ->lockForUpdate()
                ->findOrFail($this->payoutId);
            $payment = $payout->payment()->lockForUpdate()->firstOrFail();

            if ($payout->status === PayoutStatus::Succeeded) {
                return;
            }

            if ($payout->next_retry_at !== null && $payout->next_retry_at->isFuture()) {
                $this->release($payout->next_retry_at->diffInSeconds(now()));

                return;
            }

            if ($payment->disputes()->where('status', 'open')->exists()) {
                return;
            }

            try {
                $response = $gateway->payout($payment, $payout);
                $payout->provider_payout_id = $response['id'];

                if ($response['status'] === 'succeeded') {
                    $payout->status = PayoutStatus::Succeeded;
                    $payout->last_error = null;
                    $payout->next_retry_at = null;
                    $payout->save();

                    if ($payment->status->value === 'released') {
                        $payment->status = PaymentStatus::PaidOut;
                        $payment->save();
                    }
                } elseif (in_array($response['status'], ['failed', 'canceled'], true)) {
                    $this->markRetry($payout, 'YooKassa reported '.$response['status']);
                } else {
                    $payout->save();
                }
            } catch (\Throwable $exception) {
                $this->markRetry($payout, $exception->getMessage());
                throw $exception;
            }

            PaymentEvent::query()->create([
                'payment_id' => $payment->getKey(),
                'provider' => $payment->provider,
                'event_type' => 'payout.processed',
                'metadata' => [
                    'payout_id' => (int) $payout->getKey(),
                    'retry_count' => $payout->retry_count,
                ],
                'processed_at' => CarbonImmutable::now('UTC'),
            ]);
        });
    }

    private function markRetry(Payout $payout, string $error): void
    {
        $payout->status = PayoutStatus::Failed;
        $payout->retry_count++;
        $payout->next_retry_at = CarbonImmutable::now('UTC')->addMinutes(
            min(1440, 5 * (2 ** min(8, $payout->retry_count - 1))),
        );
        $payout->last_error = mb_substr($error, 0, 4000);
        $payout->save();
    }
}
