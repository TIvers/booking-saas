<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePlatformPaymentAdministrator
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $adminEmails = array_map('strtolower', config('payments.platform_admin_emails', []));

        if ($user === null || ! in_array(strtolower((string) $user->email), $adminEmails, true)) {
            return response()->json(['message' => 'You are not authorized to administer platform payments.'], 403);
        }

        return $next($request);
    }
}
