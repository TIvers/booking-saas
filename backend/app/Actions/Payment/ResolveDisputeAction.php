<?php

declare(strict_types=1);

namespace App\Actions\Payment;

use App\Enums\DisputeStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Jobs\ProcessPaymentPayout;
use App\Models\Dispute;
use App\Models\PaymentEvent;
use App\Models\Payout;
use App\Models\SupportTicket;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

class ResolveDisputeAction
{
    public function execute(
        Dispute $dispute,
        string $decision,
        ?int $adminUserId = null,
        ?int $platformUserId = null,
    ): Dispute {
        if (! in_array($decision, ['refund', 'payout'], true)) {
            throw new DomainException('Unsupported dispute decision.');
        }

        return DB::transaction(function () use ($dispute, $decision, $adminUserId, $platformUserId): Dispute {
            $dispute = Dispute::query()
                ->lockForUpdate()
                ->findOrFail($dispute->getKey());

            if ($dispute->status !== DisputeStatus::Open) {
                throw new DomainException('The dispute is already resolved.');
            }

            $payment = $dispute->payment()->lockForUpdate()->firstOrFail();
            $tenant = app()->bound('currentTenant') ? app('currentTenant') : null;

            if ($decision === 'refund') {
                app(RefundPaymentAction::class)->execute($payment, 0, $adminUserId);
                $dispute->status = DisputeStatus::Resolved;
                $dispute->decision = 'refund';
                $dispute->decided_by = $adminUserId;
                $dispute->decided_by_platform_user_id = $platformUserId;
                $dispute->decided_at = CarbonImmutable::now('UTC');
                $dispute->save();
            } else {
                if ($tenant?->is_frozen || $tenant?->archived_at !== null) {
                    throw new DomainException('A frozen organization cannot receive this payout.');
                }

                $dispute->status = DisputeStatus::Resolved;
                $dispute->decision = 'payout';
                $dispute->decided_by = $adminUserId;
                $dispute->decided_by_platform_user_id = $platformUserId;
                $dispute->decided_at = CarbonImmutable::now('UTC');
                $dispute->save();

                app(TransitionPaymentAction::class)->execute(
                    $payment,
                    PaymentStatus::Released,
                    'dispute.resolved_payout',
                    $adminUserId,
                );
                $payout = Payout::query()->firstOrCreate(
                    ['payment_id' => $payment->getKey()],
                    [
                        'payment_account_id' => $payment->payment_account_id,
                        'amount_cents' => $payment->amount_cents - $payment->platform_fee_cents,
                        'recipient_id' => $payment->paymentAccount->recipient_id,
                        'idempotency_key' => 'payout-dispute-'.$payment->getKey(),
                        'status' => PayoutStatus::Pending,
                    ],
                );
                ProcessPaymentPayout::dispatch((int) $payout->getKey())->afterCommit();
            }

            PaymentEvent::query()->create([
                'payment_id' => $payment->getKey(),
                'provider' => $payment->provider,
                'event_type' => 'dispute.resolved',
                'actor_user_id' => $adminUserId,
                'actor_platform_user_id' => $platformUserId,
                'metadata' => [
                    'dispute_id' => (int) $dispute->getKey(),
                    'decision' => $decision,
                    'platform_user_id' => $platformUserId,
                ],
                'processed_at' => CarbonImmutable::now('UTC'),
            ]);
            SupportTicket::query()
                ->where('linked_dispute_id', $dispute->getKey())
                ->whereIn('status', ['open', 'assigned'])
                ->update([
                    'status' => 'resolved',
                    'resolution' => $decision === 'refund'
                        ? 'Предоплата возвращается клиенту.'
                        : 'Предоплата направлена компании.',
                    'resolved_by_platform_user_id' => $platformUserId,
                    'resolved_at' => CarbonImmutable::now('UTC'),
                ]);

            return $dispute;
        });
    }
}
