<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Models\PlatformUser;
use App\Services\Auth\AdaptiveCaptchaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class PlatformAuthController
{
    public function login(Request $request, AdaptiveCaptchaService $captcha): JsonResponse
    {
        $data = $request->validate([
            'username' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'password' => ['required', 'string'],
            'captcha_token' => ['sometimes', 'nullable', 'string', 'max:2048'],
        ]);
        if ($challengeResponse = $captcha->requireIfNeeded($request, 'login')) {
            return $challengeResponse;
        }

        $login = mb_strtolower(trim((string) ($data['username'] ?? $data['email'] ?? '')));
        if ($login === '') {
            return response()->json(['message' => 'Введите логин.'], 422);
        }

        $user = PlatformUser::query()
            ->where(function ($query) use ($login): void {
                $query->where('username', $login)
                    ->orWhere('email', $login);
            })
            ->whereNull('disabled_at')
            ->first();

        if ($user === null || ! Hash::check($data['password'], $user->password)) {
            $captcha->recordFailure($request, 'login');

            return response()->json(['message' => 'Неверный логин или пароль.'], 422);
        }

        $captcha->clear($request, 'login');
        Auth::guard('platform')->login($user);
        $request->session()->regenerate();

        return response()->json(['data' => ['user' => $this->userPayload($user)]]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var PlatformUser $user */
        $user = $request->user('platform');
        if ($user->disabled_at !== null) {
            $impersonationId = $request->session()->pull('platform_impersonation_id');
            if ($impersonationId !== null) {
                DB::transaction(function () use ($impersonationId, $user): void {
                    DB::select("select set_config('app.platform_access', 'true', true)");
                    DB::table('platform_impersonations')
                        ->where('id', $impersonationId)
                        ->where('platform_user_id', $user->getKey())
                        ->whereNull('ended_at')
                        ->update(['ended_at' => now(), 'updated_at' => now()]);
                });
                Auth::guard('web')->logout();
            }
            Auth::guard('platform')->logout();
            $request->session()->regenerate();

            return response()->json(['message' => 'Platform access is disabled.'], 401);
        }

        return response()->json([
            'data' => [
                'user' => $this->userPayload($user),
                'impersonating' => $request->session()->has('platform_impersonation_id'),
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $impersonationId = $request->session()->pull('platform_impersonation_id');
        if ($impersonationId !== null) {
            DB::table('platform_impersonations')
                ->where('id', $impersonationId)
                ->where('platform_user_id', $request->user('platform')->getKey())
                ->whereNull('ended_at')
                ->update(['ended_at' => now(), 'updated_at' => now()]);
        }

        Auth::guard('web')->logout();
        Auth::guard('platform')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['data' => ['logged_out' => true]]);
    }

    /**
     * @return array{id: int, name: string, username: string, role: string}
     */
    private function userPayload(PlatformUser $user): array
    {
        return [
            'id' => (int) $user->getKey(),
            'name' => $user->name,
            'username' => $user->username,
            'role' => $user->role->value,
        ];
    }
}
