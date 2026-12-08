<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\AccountType;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Auth\AdaptiveCaptchaService;
use App\Services\Auth\EmailVerificationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class CustomerPortalController
{
    public function register(Request $request, EmailVerificationService $emailVerification): JsonResponse
    {
        $request->merge([
            'username' => mb_strtolower(trim((string) $request->input('username'))),
            'email' => mb_strtolower(trim((string) $request->input('email'))),
        ]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => [
                'required',
                'string',
                'max:32',
                'regex:/^[a-z0-9][a-z0-9_.-]{2,31}$/',
                Rule::unique('users', 'username')
                    ->where('account_type', AccountType::Customer->value),
            ],
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')
                    ->where('account_type', AccountType::Customer->value),
            ],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
            'verification_channel' => ['sometimes', Rule::in(['code', 'link'])],
        ]);

        $userId = (int) DB::selectOne(
            "SELECT nextval(pg_get_serial_sequence('users', 'id')) AS id"
        )->id;
        $now = now();

        DB::table('users')->insert([
            'id' => $userId,
            'name' => $data['name'],
            'email' => $data['email'],
            'account_type' => AccountType::Customer->value,
            'password' => Hash::make($data['password']),
            'username' => $data['username'],
            'password_set_at' => $now,
            'email_verification_pending' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $user = User::query()->findOrFail($userId);
        $verification = $emailVerification->issue(
            $user,
            null,
            $data['email'],
            'registration',
            $data['verification_channel'] ?? 'link',
        );

        return response()->json([
            'data' => [
                'status' => 'verification_required',
                'verification' => $verification,
            ],
        ], Response::HTTP_ACCEPTED);
    }

    public function verifyEmailCode(Request $request, EmailVerificationService $emailVerification): JsonResponse
    {
        $data = $request->validate([
            'challenge_id' => ['required', 'uuid'],
            'code' => ['required', 'digits:6'],
        ]);
        $user = $emailVerification->verifyCode($data['challenge_id'], $data['code']);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['data' => $this->userPayload($user)]);
    }

    public function verifyEmailLink(Request $request, EmailVerificationService $emailVerification): JsonResponse
    {
        $data = $request->validate([
            'challenge_id' => ['required', 'uuid'],
            'token' => ['required', 'string', 'max:128'],
        ]);
        $user = $emailVerification->verifyLink($data['challenge_id'], $data['token']);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['data' => $this->userPayload($user)]);
    }

    public function resendEmailVerification(Request $request, EmailVerificationService $emailVerification): JsonResponse
    {
        $data = $request->validate([
            'challenge_id' => ['required', 'uuid'],
            'verification_channel' => ['required', Rule::in(['code', 'link'])],
        ]);

        return response()->json([
            'data' => $emailVerification->resend(
                $data['challenge_id'],
                null,
                $data['verification_channel'],
            ),
        ], Response::HTTP_ACCEPTED);
    }

    public function login(Request $request, AdaptiveCaptchaService $captcha): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'captcha_token' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'remember' => ['sometimes', 'boolean'],
        ]);
        if ($challengeResponse = $captcha->requireIfNeeded($request, 'login')) {
            return $challengeResponse;
        }

        $login = mb_strtolower(trim($data['login']));
        $user = User::query()
            ->where('account_type', AccountType::Customer->value)
            ->whereRaw('LOWER(email) = ?', [$login])
            ->first();
        $user ??= User::query()
            ->where('account_type', AccountType::Customer->value)
            ->whereRaw('LOWER(username) = ?', [$login])
            ->first();

        if ($user === null || ! Hash::check($data['password'], $user->getAuthPassword())) {
            $captcha->recordFailure($request, 'login');

            throw ValidationException::withMessages([
                'login' => ['Неверный логин или пароль.'],
            ]);
        }

        $captcha->clear($request, 'login');
        if (
            $user->email_verification_pending
            || ($user->email !== null && $user->email_verified_at === null)
        ) {
            throw ValidationException::withMessages([
                'login' => ['Подтвердите электронную почту перед входом.'],
            ]);
        }

        DB::select(
            "select set_config('app.auth_user_id', ?, true)",
            [(string) $user->getKey()],
        );
        Auth::guard('web')->login($user, (bool) ($data['remember'] ?? false));
        $request->session()->regenerate();

        return response()->json(['data' => $this->userPayload($user)]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->userPayload($this->customer($request))]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $this->customer($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9\s().-]{7,32}$/'],
            'home_latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'home_longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'home_address' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        if (array_key_exists('home_latitude', $data) !== array_key_exists('home_longitude', $data)) {
            throw ValidationException::withMessages([
                'home_latitude' => ['Координаты местоположения нужно передать вместе.'],
            ]);
        }

        $user->name = trim($data['name']);
        $user->phone = isset($data['phone']) ? trim($data['phone']) : null;
        if (array_key_exists('home_latitude', $data)) {
            $user->home_latitude = $data['home_latitude'];
            $user->home_longitude = $data['home_longitude'];
        }
        if (array_key_exists('home_address', $data)) {
            $user->home_address = isset($data['home_address']) && trim($data['home_address']) !== ''
                ? trim($data['home_address'])
                : null;
        }
        $user->save();

        return response()->json([
            'data' => [
                'name' => $user->name,
                'phone' => $user->phone,
                'home_latitude' => $user->home_latitude === null ? null : (float) $user->home_latitude,
                'home_longitude' => $user->home_longitude === null ? null : (float) $user->home_longitude,
                'home_address' => $user->home_address,
            ],
        ]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $user = $this->customer($request);
        $data = $request->validate([
            'use_organization_theme' => ['required', 'boolean'],
        ]);

        $user->use_organization_theme = $data['use_organization_theme'];
        $user->save();

        return response()->json([
            'data' => [
                'interface_theme' => $user->interface_theme,
                'use_organization_theme' => (bool) $user->use_organization_theme,
                'adapt_interface_to_organization' => (bool) $user->adapt_interface_to_organization,
            ],
        ]);
    }

    public function updateUsername(Request $request): JsonResponse
    {
        $user = $this->customer($request);
        $request->merge(['username' => mb_strtolower(trim((string) $request->input('username')))]);
        DB::select("SELECT set_config('app.google_email_lookup', 'on', true)");
        $data = $request->validate([
            'username' => [
                'required',
                'string',
                'max:32',
                'regex:/^[a-z0-9][a-z0-9_.-]{2,31}$/',
                Rule::unique('users', 'username')
                    ->where('account_type', AccountType::Customer->value)
                    ->ignore($user->getKey()),
            ],
        ]);

        $user->username = $data['username'];

        try {
            $user->save();
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? (string) $exception->getCode()) !== '23505') {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'username' => ['This login is already in use.'],
            ]);
        }

        return response()->json(['data' => ['username' => $user->username]]);
    }

    public function updateEmail(
        Request $request,
        EmailVerificationService $emailVerification,
    ): JsonResponse {
        $user = $this->customer($request);
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'verification_channel' => ['sometimes', Rule::in(['code', 'link'])],
        ]);

        if ($user->email === $data['email'] && $user->email_verified_at !== null) {
            return response()->json([
                'data' => [
                    'email' => $user->email,
                    'email_verified' => true,
                    'verification_required' => false,
                ],
            ]);
        }

        DB::select("SELECT set_config('app.google_email_lookup', 'on', true)");
        $emailOwner = User::query()
            ->where('account_type', AccountType::Customer->value)
            ->whereRaw('LOWER(email) = ?', [$data['email']])
            ->where('id', '<>', $user->getKey())
            ->exists();

        if ($emailOwner) {
            throw ValidationException::withMessages([
                'email' => ['The email address is already registered.'],
            ]);
        }

        $verification = $emailVerification->issue(
            $user,
            null,
            $data['email'],
            'email_update',
            $data['verification_channel'] ?? 'link',
        );

        return response()->json([
            'data' => [
                'email' => $data['email'],
                'email_verified' => false,
                'verification_required' => true,
                'verification' => $verification,
            ],
        ], Response::HTTP_ACCEPTED);
    }

    public function setPassword(Request $request): JsonResponse
    {
        $user = $this->customer($request);
        $data = $request->validate([
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);

        if ($user->email === null || $user->email_verified_at === null) {
            throw ValidationException::withMessages([
                'email' => ['Verify an email address before setting a password.'],
            ]);
        }

        $user->password = $data['password'];
        $user->password_set_at = now();
        $user->save();
        Auth::guard('web')->setUser($user);

        return response()->json(['data' => ['has_password' => true]]);
    }

    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function ensureTenant(Request $request): Response
    {
        $user = $request->user();
        if ($user === null || $user->account_type !== AccountType::Customer) {
            return response()->noContent();
        }

        $data = $request->validate([
            'tenant_slug' => ['required', 'string', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
        ]);
        $entry = DB::table('tenant_slug_directory')
            ->where('slug', $data['tenant_slug'])
            ->first(['tenant_id']);
        abort_if($entry === null, 404, 'Organization not found.');

        try {
            DB::transaction(function () use ($entry, $user): void {
                DB::select(
                    "select set_config('app.tenant_id', ?, true)",
                    [(string) $entry->tenant_id],
                );
                $tenant = Tenant::query()->findOrFail($entry->tenant_id);
                app()->instance('currentTenant', $tenant);
                $membership = Membership::query()->firstOrCreate(
                    ['user_id' => $user->getAuthIdentifier()],
                    ['role' => Role::Customer],
                );
                abort_unless($membership->role === Role::Customer, 403);
            });
        } finally {
            app()->forgetInstance('currentTenant');
        }

        return response()->noContent();
    }

    public function bookings(Request $request): JsonResponse
    {
        $user = $this->customer($request);
        $bookings = [];
        $tenantIds = DB::table('bookings')
            ->where('customer_id', $user->getAuthIdentifier())
            ->distinct()
            ->pluck('tenant_id');
        $directory = DB::table('tenant_slug_directory')
            ->whereIn('tenant_id', $tenantIds)
            ->orderBy('slug')
            ->get(['tenant_id', 'slug']);

        try {
            foreach ($directory as $entry) {
                DB::select(
                    "select set_config('app.tenant_id', ?, true)",
                    [(string) $entry->tenant_id],
                );
                $tenant = Tenant::query()->find($entry->tenant_id);
                if ($tenant === null) {
                    continue;
                }

                app()->instance('currentTenant', $tenant);

                $tenantBookings = Booking::query()
                    ->with(['service', 'staff.location', 'resource.location'])
                    ->where('customer_id', $user->getAuthIdentifier())
                    ->get();

                foreach ($tenantBookings as $booking) {
                    $bookings[] = [
                        'id' => (int) $booking->getKey(),
                        'organization_name' => $tenant->name,
                        'organization_slug' => $entry->slug,
                        'service_name' => $booking->resource?->name ?? $booking->service?->name,
                        'guest_count' => $booking->guest_count,
                        'staff_name' => $booking->staff?->display_name,
                        'location_name' => $booking->resource?->location?->name
                            ?? $booking->staff?->location?->name,
                        'timezone' => $booking->resource?->location?->timezone
                            ?? $booking->staff?->location?->timezone
                            ?? $tenant->timezone,
                        'starts_at' => $booking->starts_at?->toIso8601String(),
                        'ends_at' => $booking->ends_at?->toIso8601String(),
                        'status' => $booking->status->value,
                    ];
                }
            }
        } finally {
            app()->forgetInstance('currentTenant');
        }

        usort(
            $bookings,
            static fn (array $left, array $right): int => CarbonImmutable::parse($right['starts_at'])
                ->getTimestamp() <=> CarbonImmutable::parse($left['starts_at'])->getTimestamp(),
        );

        return response()->json([
            'data' => $bookings,
            'meta' => ['total' => count($bookings)],
        ]);
    }

    private function customer(Request $request): User
    {
        $user = $request->user();
        abort_unless($user !== null && $user->account_type === AccountType::Customer, 401);

        return $user;
    }

    private function userPayload(User $user): array
    {
        return [
            'user' => [
                'id' => (int) $user->getKey(),
                'account_type' => $user->account_type->value,
                'name' => $user->name,
                'email' => $user->email,
                'email_verified' => $user->email_verified_at !== null,
                'phone' => $user->phone,
                'home_latitude' => $user->home_latitude === null ? null : (float) $user->home_latitude,
                'home_longitude' => $user->home_longitude === null ? null : (float) $user->home_longitude,
                'home_address' => $user->home_address,
                'username' => $user->username,
                'interface_theme' => $user->interface_theme,
                'use_organization_theme' => (bool) $user->use_organization_theme,
                'adapt_interface_to_organization' => (bool) $user->adapt_interface_to_organization,
                'has_password' => $user->password_set_at !== null,
                'telegram_linked' => $user->identities()->where('provider', 'telegram')->exists(),
                'google_linked' => $user->identities()->where('provider', 'google')->exists(),
            ],
            'role' => Role::Customer->value,
        ];
    }
}
