<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Payment\HandleYooKassaWebhookAction;
use App\Contracts\Payments\PaymentGateway;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\IpUtils;

class YooKassaWebhookController
{
    public function __invoke(
        Request $request,
        PaymentGateway $gateway,
        HandleYooKassaWebhookAction $action,
    ): JsonResponse {
        if (config('payments.driver') !== 'yookassa') {
            abort(404);
        }

        $ip = $request->ip();
        $allowedIps = config('payments.yookassa_webhook_ips', []);

        if ($ip === null || ! IpUtils::checkIp($ip, $allowedIps)) {
            abort(403, 'The YooKassa webhook source is not allowed.');
        }

        $event = $gateway->parseWebhook($request->all());
        $resource = $gateway->retrieveWebhookResource($event);
        $tenantId = filter_var(
            $resource['metadata']['tenant_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );

        if ($tenantId === false || $tenantId === null) {
            abort(422, 'The verified YooKassa object does not identify a tenant.');
        }

        DB::transaction(function () use ($tenantId, $event, $resource, $action, $request): void {
            DB::select("select set_config('app.tenant_id', ?, true)", [(string) $tenantId]);
            $tenant = Tenant::query()->withoutGlobalScopes()->findOrFail($tenantId);
            app()->instance('currentTenant', $tenant);
            $request->attributes->set('tenant_id', $tenantId);
            $request->attributes->set('tenant', $tenant);

            try {
                $action->execute($event, $resource);
            } finally {
                app()->forgetInstance('currentTenant');
            }
        });

        return response()->json(['received' => true]);
    }
}
