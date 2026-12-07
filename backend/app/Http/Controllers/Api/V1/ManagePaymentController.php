<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Models\Dispute;
use App\Models\Payment;
use App\Models\Payout;
use Illuminate\Http\JsonResponse;

class ManagePaymentController
{
    public function __invoke(): JsonResponse
    {
        $payments = Payment::query()
            ->with(['booking.service', 'booking.resource', 'payouts', 'disputes'])
            ->latest()
            ->limit(50)
            ->get()
            ->map(static fn (Payment $payment): array => [
                'id' => (int) $payment->getKey(),
                'status' => $payment->status->value,
                'amount_cents' => $payment->amount_cents,
                'currency' => $payment->currency,
                'created_at' => $payment->created_at?->toIso8601String(),
                'booking' => [
                    'id' => (int) $payment->booking->getKey(),
                    'starts_at' => $payment->booking->starts_at?->toIso8601String(),
                    'service_name' => $payment->booking->resource?->name
                        ?? $payment->booking->service?->name
                        ?? 'Бронирование',
                ],
                'payouts' => $payment->payouts->map(static fn (Payout $payout): array => [
                    'id' => (int) $payout->getKey(),
                    'amount_cents' => $payout->amount_cents,
                    'status' => $payout->status->value,
                    'created_at' => $payout->created_at?->toIso8601String(),
                ]),
                'disputes' => $payment->disputes->map(static fn (Dispute $dispute): array => [
                    'id' => (int) $dispute->getKey(),
                    'reason' => $dispute->reason,
                    'status' => $dispute->status->value,
                    'decision' => $dispute->decision,
                    'created_at' => $dispute->created_at?->toIso8601String(),
                ]),
            ]);

        $openDisputes = Dispute::query()
            ->where('status', 'open')
            ->with(['payment.booking.service', 'payment.booking.resource'])
            ->latest()
            ->get()
            ->map(static fn (Dispute $dispute): array => [
                'id' => (int) $dispute->getKey(),
                'payment_id' => (int) $dispute->payment_id,
                'reason' => $dispute->reason,
                'created_at' => $dispute->created_at?->toIso8601String(),
                'service_name' => $dispute->payment->booking->resource?->name
                    ?? $dispute->payment->booking->service?->name
                    ?? 'Бронирование',
            ]);

        return response()->json([
            'data' => [
                'payments' => $payments,
                'open_disputes' => $openDisputes,
            ],
        ]);
    }
}
