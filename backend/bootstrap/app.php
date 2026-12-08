<?php

use App\Http\Middleware\EnsurePlatformPaymentAdministrator;
use App\Http\Middleware\EnsureTenantManager;
use App\Http\Middleware\EnsureTenantMembership;
use App\Http\Middleware\EnsureTenantStaff;
use App\Http\Middleware\FormatApiErrorResponse;
use App\Http\Middleware\PlatformDatabaseContext;
use App\Http\Middleware\PlatformReviewIdentityContext;
use App\Http\Middleware\PortalContext;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\SetPostgresTenantContext;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->prepend(FormatApiErrorResponse::class);
        // Tenant context must be set before Sanctum session reads and route model binding.
        $middleware->prependToGroup('api', [
            SetPostgresTenantContext::class,
            ResolveTenant::class,
        ]);
        $middleware->prependToPriorityList(
            AuthenticatesRequests::class,
            PortalContext::class,
        );
        $middleware->alias([
            'tenant.member' => EnsureTenantMembership::class,
            'tenant.manager' => EnsureTenantManager::class,
            'tenant.staff' => EnsureTenantStaff::class,
            'payments.platform_admin' => EnsurePlatformPaymentAdministrator::class,
            'platform.context' => PlatformDatabaseContext::class,
            'portal.context' => PortalContext::class,
            'platform.review.identity' => PlatformReviewIdentityContext::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
