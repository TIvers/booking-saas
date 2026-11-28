<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class PlatformDatabaseContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $platformUser = $request->user('platform');

        if (
            $platformUser === null
            || (
                $platformUser->disabled_at !== null
                && ! $request->is('api/v1/platform/impersonate/stop')
            )
        ) {
            return response()->json(['message' => 'Platform access is disabled.'], 403);
        }

        $connection = DB::connection();
        $initialTransactionLevel = $connection->transactionLevel();
        $connection->beginTransaction();

        try {
            $connection->select("select set_config('app.platform_access', 'true', true)");
            $response = $next($request);

            if ($response->getStatusCode() < 400) {
                $connection->commit();
            } else {
                $connection->rollBack();
            }

            return $response;
        } catch (Throwable $exception) {
            while ($connection->transactionLevel() > $initialTransactionLevel) {
                $connection->rollBack();
            }

            throw $exception;
        } finally {
            app()->forgetInstance('currentTenant');
        }
    }
}
