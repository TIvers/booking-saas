<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\AccountType;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class CustomerPortalController
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);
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
            throw ValidationException::withMessages([
                'login' => ['Неверный логин или пароль.'],
            ]);
        }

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
                    ->with(['service', 'staff.location'])
                    ->where('customer_id', $user->getAuthIdentifier())
                    ->get();

                foreach ($tenantBookings as $booking) {
                    $bookings[] = [
                        'id' => (int) $booking->getKey(),
                        'organization_name' => $tenant->name,
                        'organization_slug' => $entry->slug,
                        'service_name' => $booking->service?->name,
                        'staff_name' => $booking->staff?->display_name,
                        'location_name' => $booking->staff?->location?->name,
                        'timezone' => $booking->staff?->location?->timezone ?? $tenant->timezone,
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
                'username' => $user->username,
                'has_password' => $user->password_set_at !== null,
                'telegram_linked' => $user->identities()->where('provider', 'telegram')->exists(),
                'google_linked' => $user->identities()->where('provider', 'google')->exists(),
            ],
            'role' => Role::Customer->value,
        ];
    }
}
