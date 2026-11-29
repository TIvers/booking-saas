<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class PortalContext
{
    public function handle(Request $request, Closure $next, string $portal): Response
    {
        $connection = DB::connection();
        $initialTransactionLevel = $connection->transactionLevel();
        $connection->beginTransaction();

        try {
            $sessionKey = Auth::guard('web')->getName();
            $userId = $request->hasSession() ? $request->session()->get($sessionKey) : null;

            $connection->select("select set_config('app.tenant_id', '', true)");
            $connection->select(
                "select set_config('app.auth_user_id', ?, true)",
                [is_numeric($userId) && (int) $userId > 0 ? (string) $userId : ''],
            );
            if ($portal === 'customer') {
                $connection->select("select set_config('app.customer_portal', 'true', true)");
            } elseif ($portal === 'organization') {
                $connection->select("select set_config('app.organization_portal', 'true', true)");
            } else {
                throw new \LogicException('A supported portal context is required.');
            }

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
        }
    }
}
