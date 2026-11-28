<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\PlatformRole;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsurePlatformPaymentAdministrator
{
    public function handle(Request $request, Closure $next): Response
    {
        $platformUser = Auth::guard('platform')->user();

        if (
            $platformUser !== null
            && $platformUser->disabled_at === null
            && in_array($platformUser->role, [PlatformRole::Superuser, PlatformRole::Operator], true)
        ) {
            return $next($request);
        }

        $user = $request->user();
        $adminEmails = array_map('strtolower', config('payments.platform_admin_emails', []));

        if ($user === null || ! in_array(strtolower((string) $user->email), $adminEmails, true)) {
            return response()->json(['message' => 'You are not authorized to administer platform payments.'], 403);
        }

        return $next($request);
    }
}
