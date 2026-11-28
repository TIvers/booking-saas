<?php

declare(strict_types=1);

namespace App\Actions\Payment;

use App\Enums\DisputeStatus;
use App\Enums\PaymentStatus;
use App\Models\Dispute;
use App\Models\PaymentEvent;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

class ResolveDisputeAction
{
    public function execute(Dispute $dispute, string $decision, int $adminUserId): Dispute
    {
        if (! in_array($decision, ['refund', 'payout'], true)) {
            throw new DomainException('Unsupported dispute decision.');
        }

        return DB::transaction(function () use ($dispute, $decision, $adminUserId): Dispute {
            $dispute = Dispute::query()
                ->lockForUpdate()
                ->findOrFail($dispute->getKey());

            if ($dispute->status !== DisputeStatus::Open) {
                throw new DomainException('The dispute is already resolved.');
            }

            $payment = $dispute->payment()->lockForUpdate()->firstOrFail();

            if ($decision === 'refund') {
                app(RefundPaymentAction::class)->execute($payment, 0, $adminUserId);
                $dispute->status = DisputeStatus::Resolved;
                $dispute->decision = 'refund';
                $dispute->decided_by = $adminUserId;
                $dispute->decided_at = CarbonImmutable::now('UTC');
                $dispute->save();
            } else {
                app(TransitionPaymentAction::class)->execute(
                    $payment,
                    PaymentStatus::Released,
                    'dispute.resolved_payout',
                    $adminUserId,
                );
                $dispute->status = DisputeStatus::Resolved;
                $dispute->decision = 'payout';
                $dispute->decided_by = $adminUserId;
                $dispute->decided_at = CarbonImmutable::now('UTC');
                $dispute->save();
            }

            PaymentEvent::query()->create([
                'payment_id' => $payment->getKey(),
                'provider' => $payment->provider,
                'event_type' => 'dispute.resolved',
                'actor_user_id' => $adminUserId,
                'metadata' => ['dispute_id' => (int) $dispute->getKey(), 'decision' => $decision],
                'processed_at' => CarbonImmutable::now('UTC'),
            ]);

            return $dispute;
        });
    }
}
