<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\AccountType;
use App\Enums\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Auth\AdaptiveCaptchaService;
use App\Services\Auth\EmailVerificationService;
use App\Services\Auth\PasswordResetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class OrganizationPortalController
{
    public function requestPasswordReset(
        Request $request,
        PasswordResetService $passwordReset,
        AdaptiveCaptchaService $captcha,
    ): JsonResponse {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'captcha_token' => ['sometimes', 'nullable', 'string', 'max:2048'],
        ]);

        if ($challengeResponse = $captcha->requireIfNeeded($request, 'password-reset')) {
            return $challengeResponse;
        }

        $login = mb_strtolower(trim($data['email']));
        $user = User::query()
            ->where('account_type', AccountType::Organization->value)
            ->whereRaw('LOWER(email) = ?', [$login])
            ->whereNotNull('email_verified_at')
            ->where('email_verification_pending', false)
            ->first();

        if ($user !== null) {
            DB::select(
                "select set_config('app.auth_user_id', ?, true)",
                [(string) $user->getKey()],
            );
            $membership = DB::table('memberships')
                ->where('user_id', $user->getKey())
                ->whereIn('role', [Role::Owner->value, Role::Manager->value])
                ->orderBy('tenant_id')
                ->first(['tenant_id']);

            if ($membership !== null) {
                DB::select(
                    "select set_config('app.tenant_id', ?, true)",
                    [(string) $membership->tenant_id],
                );
                $tenant = Tenant::query()->find((int) $membership->tenant_id);
                if ($tenant !== null) {
                    $passwordReset->request(
                        $user->email,
                        AccountType::Organization,
                        $tenant,
                        allowOrganizationManager: true,
                    );
                }
            }
        }

        $captcha->recordRequest($request, 'password-reset');

        return response()->json([
            'data' => [
                'message' => 'Если аккаунт с таким email может восстановить пароль, мы отправили ссылку на почту.',
            ],
        ]);
    }

    public function login(
        Request $request,
        EmailVerificationService $emailVerification,
        AdaptiveCaptchaService $captcha,
    ): JsonResponse {
        $credentials = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'captcha_token' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'verification_channel' => ['sometimes', Rule::in(['code', 'link'])],
        ]);
        if ($challengeResponse = $captcha->requireIfNeeded($request, 'login')) {
            return $challengeResponse;
        }

        $login = mb_strtolower(trim($credentials['login']));
        $users = User::query()
            ->where('account_type', AccountType::Organization->value)
            ->where(function ($query) use ($login): void {
                $query->whereRaw('LOWER(email) = ?', [$login])
                    ->orWhereRaw('LOWER(username) = ?', [$login]);
            })
            ->get();

        if ($users->isEmpty()) {
            DB::select(
                "select set_config('app.organization_portal_login', ?, true)",
                [$login],
            );
            $userIds = DB::table('memberships')
                ->whereNotNull('username')
                ->whereRaw('LOWER(username) = ?', [$login])
                ->distinct()
                ->pluck('user_id');
            $users = User::query()
                ->where('account_type', AccountType::Organization->value)
                ->whereIn('id', $userIds)
                ->get();
        }

        $user = $users->first(
            fn (User $candidate): bool => Hash::check(
                $credentials['password'],
                $candidate->getAuthPassword(),
            ),
        );
        if ($user === null) {
            $this->rejectCredentials($request, $captcha);
        }

        $captcha->clear($request, 'login');
        DB::select(
            "select set_config('app.auth_user_id', ?, true)",
            [(string) $user->getKey()],
        );
        $memberships = DB::table('memberships')
            ->where('user_id', $user->getKey())
            ->whereIn('role', [
                Role::Owner->value,
                Role::Manager->value,
                Role::Staff->value,
            ])
            ->orderBy('tenant_id')
            ->get(['tenant_id', 'role']);

        $organizations = [];
        $verificationTenant = null;

        foreach ($memberships as $membership) {
            $tenantId = (int) $membership->tenant_id;
            DB::select(
                "select set_config('app.tenant_id', ?, true)",
                [(string) $tenantId],
            );
            $tenant = Tenant::query()->find($tenantId);
            $slug = DB::table('tenant_slug_directory')
                ->where('tenant_id', $tenantId)
                ->value('slug');

            if ($tenant === null || ! is_string($slug)) {
                continue;
            }

            if (
                $membership->role === Role::Staff->value
                && ! DB::table('staff')
                    ->where('tenant_id', $tenantId)
                    ->where('user_id', $user->getKey())
                    ->where('is_active', true)
                    ->exists()
            ) {
                continue;
            }

            $organizations[] = [
                'name' => $tenant->name,
                'slug' => $slug,
                'role' => $membership->role,
            ];
            $verificationTenant ??= $tenant;
        }

        if ($organizations === [] || $verificationTenant === null) {
            $this->rejectCredentials($request, $captcha);
        }

        if (
            $user->email_verification_pending
            || ($user->email !== null && $user->email_verified_at === null)
        ) {
            $verification = $emailVerification->issue(
                $user,
                $verificationTenant,
                (string) $user->email,
                'registration',
                $credentials['verification_channel'] ?? 'link',
            );

            return response()->json([
                'data' => [
                    'status' => 'verification_required',
                    'verification' => $verification,
                    'tenant_slug' => $verificationTenant->slug,
                ],
            ], Response::HTTP_ACCEPTED);
        }

        if (
            filter_var(trim($credentials['login']), FILTER_VALIDATE_EMAIL) !== false
            && $user->email_verified_at === null
        ) {
            throw ValidationException::withMessages([
                'login' => ['Неверный логин или пароль.'],
            ]);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json([
            'data' => ['organizations' => $organizations],
        ]);
    }

    private function rejectCredentials(Request $request, AdaptiveCaptchaService $captcha): never
    {
        $captcha->recordFailure($request, 'login');

        throw ValidationException::withMessages([
            'login' => ['Неверный логин или пароль.'],
        ]);
    }
}
