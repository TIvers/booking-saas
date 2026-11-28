<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentAccountStatus;
use App\Models\PaymentAccount;
use App\Models\PaymentEvent;
use App\Models\PlatformUser;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PlatformPaymentController
{
    public function index(): JsonResponse
    {
        $accounts = [];

        foreach (DB::table('tenant_slug_directory')->orderBy('slug')->get(['tenant_id', 'slug']) as $row) {
            $tenant = $this->setTenantContext((int) $row->tenant_id);
            $account = PaymentAccount::query()->first();

            if ($account === null) {
                continue;
            }

            $accounts[] = [
                'id' => (int) $account->getKey(),
                'tenant' => [
                    'id' => (int) $tenant->getKey(),
                    'name' => $tenant->name,
                    'slug' => $row->slug,
                ],
                'legal_entity_type' => $account->legal_entity_type,
                'recipient_id_masked' => $this->mask((string) $account->recipient_id),
                'has_payout_token' => filled($account->payout_token),
                'status' => $account->status->value,
                'rejection_reason' => $account->rejection_reason,
                'updated_at' => $account->updated_at?->toIso8601String(),
            ];
        }

        return response()->json(['data' => $accounts]);
    }

    public function update(Request $request, int $paymentAccountId): JsonResponse
    {
        /** @var PlatformUser $actor */
        $actor = $request->user('platform');
        [$tenant, $account] = $this->findAccount($paymentAccountId);
        $data = $request->validate([
            'status' => ['required', Rule::in([
                PaymentAccountStatus::Active->value,
                PaymentAccountStatus::Rejected->value,
            ])],
            'rejection_reason' => ['required_if:status,rejected', 'nullable', 'string', 'max:1000'],
        ]);

        if ($data['status'] === PaymentAccountStatus::Active->value && blank($account->payout_token)) {
            abort(409, 'Нельзя активировать аккаунт без payout token.');
        }

        $previousStatus = $account->status->value;
        $account->status = PaymentAccountStatus::from($data['status']);
        $account->rejection_reason = $data['status'] === PaymentAccountStatus::Rejected->value
            ? $data['rejection_reason']
            : null;
        $account->save();
        PaymentEvent::query()->create([
            'provider' => 'yookassa',
            'event_type' => 'payment_account.status_changed',
            'actor_platform_user_id' => $actor->getKey(),
            'metadata' => [
                'payment_account_id' => (int) $account->getKey(),
                'from' => $previousStatus,
                'to' => $account->status->value,
            ],
            'processed_at' => CarbonImmutable::now('UTC'),
        ]);

        return response()->json([
            'data' => [
                'id' => (int) $account->getKey(),
                'status' => $account->status->value,
                'rejection_reason' => $account->rejection_reason,
                'tenant' => ['id' => (int) $tenant->getKey(), 'slug' => $tenant->slug],
            ],
        ]);
    }

    /**
     * @return array{0: Tenant, 1: PaymentAccount}
     */
    private function findAccount(int $paymentAccountId): array
    {
        foreach (DB::table('tenant_slug_directory')->orderBy('slug')->get(['tenant_id']) as $row) {
            $tenant = $this->setTenantContext((int) $row->tenant_id);
            $account = PaymentAccount::query()->find($paymentAccountId);
            if ($account !== null) {
                return [$tenant, $account];
            }
        }

        abort(404);
    }

    private function setTenantContext(int $tenantId): Tenant
    {
        DB::select("select set_config('app.tenant_id', ?, true)", [(string) $tenantId]);
        $tenant = Tenant::query()->findOrFail($tenantId);
        app()->instance('currentTenant', $tenant);

        return $tenant;
    }

    private function mask(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        return '****'.mb_substr($value, -4);
    }
}
