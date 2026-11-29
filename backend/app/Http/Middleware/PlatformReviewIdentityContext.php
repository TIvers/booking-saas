<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class PlatformReviewIdentityContext
{
    public function __construct(private readonly AuthManager $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        $connection = DB::connection();
        $initialTransactionLevel = $connection->transactionLevel();
        $connection->beginTransaction();

        try {
            $sessionKey = $this->auth->guard('web')->getName();
            $userId = $request->hasSession() ? $request->session()->get($sessionKey) : null;

            $connection->select(
                "select set_config('app.auth_user_id', ?, true)",
                [is_numeric($userId) && (int) $userId > 0 ? (string) $userId : ''],
            );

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
