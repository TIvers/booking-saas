<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Payment\RefundPaymentAction;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RefundPaymentController
{
    public function store(
        Request $request,
        Payment $payment,
        RefundPaymentAction $action,
    ): JsonResponse {
        $data = $request->validate([
            'amount_cents' => ['sometimes', 'integer', 'min:1'],
        ]);

        $payment = $action->execute(
            $payment,
            (int) ($data['amount_cents'] ?? 0),
            (int) $request->user()->getAuthIdentifier(),
        );

        return response()->json([
            'data' => [
                'id' => (int) $payment->getKey(),
                'status' => $payment->status->value,
                'refund_pending_cents' => $payment->refund_pending_cents,
                'refunded_cents' => $payment->refunded_cents,
            ],
        ]);
    }
}
