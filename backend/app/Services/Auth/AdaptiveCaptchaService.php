<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

class AdaptiveCaptchaService
{
    private const FAILURE_LIMIT = 3;

    private const WINDOW_SECONDS = 900;

    private const SITEVERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public function requireIfNeeded(Request $request, string $flow): ?JsonResponse
    {
        $key = $this->key($request, $flow);

        if (! RateLimiter::tooManyAttempts($key, self::FAILURE_LIMIT)) {
            return null;
        }

        $siteKey = config('services.turnstile.site_key');
        $secretKey = config('services.turnstile.secret_key');

        if (! \is_string($siteKey) || trim($siteKey) === '' || ! \is_string($secretKey) || trim($secretKey) === '') {
            return $this->unavailable();
        }
        $siteKey = trim($siteKey);
        $secretKey = trim($secretKey);

        $token = $request->input('captcha_token');
        if (! \is_string($token) || $token === '' || \strlen($token) > 2048) {
            return $this->required($siteKey);
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(5)
                ->post(self::SITEVERIFY_URL, [
                    'secret' => $secretKey,
                    'response' => $token,
                    'remoteip' => $request->ip(),
                ]);
        } catch (ConnectionException) {
            return $this->unavailable();
        }

        if (! $response->successful()) {
            return $this->unavailable();
        }

        $success = $response->json('success');
        if (! \is_bool($success)) {
            return $this->unavailable();
        }

        if (! $success) {
            return $this->invalid($siteKey);
        }

        RateLimiter::clear($key);

        return null;
    }

    public function recordFailure(Request $request, string $flow): void
    {
        RateLimiter::hit($this->key($request, $flow), self::WINDOW_SECONDS);
    }

    public function recordRequest(Request $request, string $flow): void
    {
        RateLimiter::hit($this->key($request, $flow), self::WINDOW_SECONDS);
    }

    public function clear(Request $request, string $flow): void
    {
        RateLimiter::clear($this->key($request, $flow));
    }

    private function key(Request $request, string $flow): string
    {
        return 'adaptive-captcha:'.$flow.':'.hash('sha256', (string) $request->ip());
    }

    private function required(string $siteKey): JsonResponse
    {
        return response()->json([
            'message' => 'Для продолжения подтвердите, что вы не робот.',
            'error' => 'captcha_required',
            'captcha' => ['site_key' => $siteKey],
        ], 428);
    }

    private function invalid(string $siteKey): JsonResponse
    {
        return response()->json([
            'message' => 'Проверка не пройдена. Повторите попытку.',
            'error' => 'captcha_invalid',
            'captcha' => ['site_key' => $siteKey],
        ], 422);
    }

    private function unavailable(): JsonResponse
    {
        return response()->json([
            'message' => 'Проверка временно недоступна. Попробуйте позже.',
            'error' => 'captcha_unavailable',
        ], 503);
    }
}
