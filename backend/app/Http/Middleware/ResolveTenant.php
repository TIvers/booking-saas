<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        if (
            $request->is('api/v1/onboarding')
            || $request->is('api/v1/onboarding/slug-suggestions')
            || $request->is('api/v1/webhooks/yookassa')
            || $request->is('api/v1/directory*')
            || $request->is('api/v1/news')
            || $request->is('api/v1/news/*')
            || $request->is('api/v1/platform-reviews*')
            || $request->is('api/v1/platform/news*')
            || $request->is('api/v1/customer/*')
            || $request->is('api/v1/organization/auth/*')
            || $request->is('api/v1/auth/google/config')
            || $request->is('api/v1/auth/telegram/oidc/config')
            || $request->is('api/v1/customer/auth/google')
            || $request->is('api/v1/customer/auth/telegram')
            || $request->is('api/v1/customer/auth/telegram/*')
            || $this->isGlobalPlatformEndpoint($request)
        ) {
            return $next($request);
        }

        $tenantId = $request->attributes->get('tenant_id');
        $tenant = is_int($tenantId) ? Tenant::query()->find($tenantId) : null;

        if ($tenant === null) {
            return response()->json(['message' => 'Tenant not found.'], 404);
        }

        app()->instance('currentTenant', $tenant);
        $request->attributes->set('tenant', $tenant);

        return $next($request);
    }

    private function isGlobalPlatformEndpoint(Request $request): bool
    {
        return $request->is('api/v1/platform/auth/*')
            || $request->is('api/v1/platform/operators*')
            || $request->is('api/v1/platform/organizations*')
            || $request->is('api/v1/platform/impersonate*')
            || $request->is('api/v1/platform/support/*')
            || $request->is('api/v1/platform/payment-accounts*');
    }
}
