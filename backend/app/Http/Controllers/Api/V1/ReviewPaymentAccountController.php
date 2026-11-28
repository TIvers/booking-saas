<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentAccountStatus;
use App\Models\PaymentAccount;
use App\Models\PaymentEvent;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReviewPaymentAccountController
{
    public function update(Request $request, PaymentAccount $paymentAccount): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([
                PaymentAccountStatus::Active->value,
                PaymentAccountStatus::Rejected->value,
            ])],
            'rejection_reason' => ['required_if:status,rejected', 'nullable', 'string', 'max:1000'],
        ]);

        if ($data['status'] === PaymentAccountStatus::Active->value && ! $paymentAccount->payout_token) {
            abort(409, 'A payment account without a payout token cannot be activated.');
        }

        $previousStatus = $paymentAccount->status->value;
        $paymentAccount->status = PaymentAccountStatus::from($data['status']);
        $paymentAccount->rejection_reason = $data['status'] === PaymentAccountStatus::Rejected->value
            ? $data['rejection_reason']
            : null;
        $paymentAccount->save();
        PaymentEvent::query()->create([
            'provider' => 'yookassa',
            'event_type' => 'payment_account.status_changed',
            'actor_user_id' => $request->user()->getAuthIdentifier(),
            'metadata' => [
                'from' => $previousStatus,
                'to' => $paymentAccount->status->value,
            ],
            'processed_at' => CarbonImmutable::now('UTC'),
        ]);

        return response()->json([
            'data' => [
                'id' => (int) $paymentAccount->getKey(),
                'status' => $paymentAccount->status->value,
                'rejection_reason' => $paymentAccount->rejection_reason,
            ],
        ]);
    }
}
