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

class PaymentAccountController
{
    public function show(): JsonResponse
    {
        $account = PaymentAccount::query()->first();

        return response()->json([
            'data' => [
                'account' => $account === null ? null : $this->accountPayload($account),
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'legal_entity_type' => ['required', Rule::in(['individual', 'self_employed', 'legal_entity'])],
            'recipient_id' => ['nullable', 'string', 'max:255'],
            'payout_token' => ['required', 'string', 'max:2048'],
        ]);

        $account = PaymentAccount::query()->first() ?? new PaymentAccount;
        $account->legal_entity_type = $data['legal_entity_type'];
        $account->recipient_id = $data['recipient_id'] ?? null;
        $account->payout_token = $data['payout_token'];
        $account->status = PaymentAccountStatus::Pending;
        $account->rejection_reason = null;
        $account->save();
        PaymentEvent::query()->create([
            'provider' => 'yookassa',
            'event_type' => 'payment_account.submitted',
            'actor_user_id' => $request->user()->getAuthIdentifier(),
            'metadata' => [
                'legal_entity_type' => $account->legal_entity_type,
                'has_recipient_id' => $account->recipient_id !== null,
            ],
            'processed_at' => CarbonImmutable::now('UTC'),
        ]);

        return response()->json([
            'data' => [
                'account' => $this->accountPayload($account),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function accountPayload(PaymentAccount $account): array
    {
        return [
            'id' => (int) $account->getKey(),
            'legal_entity_type' => $account->legal_entity_type,
            'recipient_id_masked' => $this->maskIdentifier($account->recipient_id),
            'has_payout_token' => (bool) $account->payout_token,
            'status' => $account->status->value,
            'rejection_reason' => $account->rejection_reason,
        ];
    }

    private function maskIdentifier(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return str_repeat('*', max(4, strlen($value) - 4)).substr($value, -4);
    }
}
