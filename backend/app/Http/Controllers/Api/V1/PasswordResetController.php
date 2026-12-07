<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\AccountType;
use App\Models\Tenant;
use App\Services\Auth\AdaptiveCaptchaService;
use App\Services\Auth\PasswordResetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PasswordResetController
{
    public function request(
        Request $request,
        PasswordResetService $passwordReset,
        AdaptiveCaptchaService $captcha,
    ): JsonResponse {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'account_type' => ['required', Rule::in([
                AccountType::Customer->value,
                AccountType::Organization->value,
            ])],
            'captcha_token' => ['sometimes', 'nullable', 'string', 'max:2048'],
        ]);

        if ($challengeResponse = $captcha->requireIfNeeded($request, 'password-reset')) {
            return $challengeResponse;
        }

        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        $passwordReset->request(
            $data['email'],
            AccountType::from($data['account_type']),
            $tenant,
        );
        $captcha->recordRequest($request, 'password-reset');

        return response()->json([
            'data' => [
                'message' => 'Если аккаунт с таким email может восстановить пароль, мы отправили ссылку на почту.',
            ],
        ]);
    }

    public function reset(Request $request, PasswordResetService $passwordReset): JsonResponse
    {
        $data = $request->validate([
            'challenge_id' => ['required', 'uuid'],
            'token' => ['required', 'string', 'size:64'],
            'account_type' => ['required', Rule::in([
                AccountType::Customer->value,
                AccountType::Organization->value,
            ])],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);

        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        $reset = $passwordReset->reset(
            $data['challenge_id'],
            $data['token'],
            $data['password'],
            AccountType::from($data['account_type']),
            $tenant,
        );

        if (! $reset) {
            return response()->json([
                'message' => 'Ссылка для сброса пароля недействительна или устарела. Запросите новую.',
            ], 422);
        }

        return response()->json([
            'data' => ['message' => 'Пароль изменён. Теперь можно войти с новым паролем.'],
        ]);
    }
}
