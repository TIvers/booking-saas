<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\AccountType;
use App\Enums\Role;
use App\Mail\ResetAccountPassword;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class PasswordResetService
{
    public function requestOrganizationFromPlatform(string $email): void
    {
        $membership = Membership::query()
            ->with('user')
            ->whereIn('role', [Role::Owner->value, Role::Manager->value])
            ->whereHas('user', fn ($query) => $query
                ->where('account_type', AccountType::Organization->value)
                ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])
                ->whereNotNull('email_verified_at')
                ->where('email_verification_pending', false))
            ->orderBy('tenant_id')
            ->first();

        if ($membership?->user === null) {
            return;
        }

        DB::select(
            "select set_config('app.tenant_id', ?, true)",
            [(string) $membership->tenant_id],
        );
        $tenant = Tenant::query()->find($membership->tenant_id);
        if ($tenant === null) {
            return;
        }

        $this->request(
            $membership->user->email,
            AccountType::Organization,
            $tenant,
        );
    }

    public function request(string $email, AccountType $accountType, Tenant $tenant): void
    {
        $role = $accountType === AccountType::Customer ? Role::Customer : Role::Owner;
        $membership = Membership::query()
            ->with('user')
            ->where('role', $role->value)
            ->whereHas('user', fn ($query) => $query
                ->where('account_type', $accountType->value)
                ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])
                ->whereNotNull('email_verified_at')
                ->where('email_verification_pending', false))
            ->first();

        if ($membership?->user === null) {
            return;
        }

        $user = $membership->user;
        $challengeId = (string) Str::uuid();
        $token = Str::random(64);
        $expiresAt = CarbonImmutable::now('UTC')->addMinutes(30);

        $created = DB::transaction(function () use ($challengeId, $token, $accountType, $tenant, $user, $expiresAt): bool {
            $lockedUser = User::query()->lockForUpdate()->find($user->getKey());

            if ($lockedUser === null) {
                return false;
            }

            $recentRequest = DB::table('password_reset_challenges')
                ->where('tenant_id', $tenant->getKey())
                ->where('user_id', $lockedUser->getKey())
                ->where('created_at', '>', CarbonImmutable::now('UTC')->subMinute())
                ->exists();

            if ($recentRequest) {
                return false;
            }

            DB::table('password_reset_challenges')
                ->where('tenant_id', $tenant->getKey())
                ->where('user_id', $lockedUser->getKey())
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now(), 'updated_at' => now()]);

            DB::table('password_reset_challenges')->insert([
                'id' => $challengeId,
                'tenant_id' => $tenant->getKey(),
                'user_id' => $lockedUser->getKey(),
                'account_type' => $accountType->value,
                'token_hash' => $this->hashToken($token),
                'expires_at' => $expiresAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return true;
        });

        if (! $created) {
            return;
        }

        $query = http_build_query([
            'tenant' => $tenant->slug,
            'account' => $accountType->value,
            'reset' => '1',
            'challenge' => $challengeId,
            'token' => $token,
        ], '', '&', PHP_QUERY_RFC3986);
        $resetUrl = rtrim((string) config('app.url'), '/').'/login?'.$query;

        Mail::to($user->email)->send(new ResetAccountPassword($resetUrl));
    }

    public function reset(
        string $challengeId,
        string $token,
        string $password,
        AccountType $accountType,
        Tenant $tenant,
    ): bool {
        return DB::transaction(function () use ($challengeId, $token, $password, $accountType, $tenant): bool {
            $challenge = DB::table('password_reset_challenges')
                ->where('id', $challengeId)
                ->where('tenant_id', $tenant->getKey())
                ->lockForUpdate()
                ->first();

            if (
                $challenge === null
                || $challenge->account_type !== $accountType->value
                || $challenge->consumed_at !== null
                || CarbonImmutable::parse($challenge->expires_at)->isPast()
            ) {
                return false;
            }

            if (! hash_equals($challenge->token_hash, $this->hashToken($token))) {
                return false;
            }

            $role = $accountType === AccountType::Customer ? Role::Customer : null;
            $membershipQuery = Membership::query()
                ->where('tenant_id', $tenant->getKey())
                ->where('user_id', $challenge->user_id);
            $membershipExists = $role !== null
                ? $membershipQuery->where('role', $role->value)->exists()
                : $membershipQuery->whereIn('role', [Role::Owner->value, Role::Manager->value])->exists();

            if (! $membershipExists) {
                return false;
            }

            $user = User::query()->lockForUpdate()->find($challenge->user_id);

            if (
                $user === null
                || $user->account_type !== $accountType
                || $user->email_verified_at === null
                || $user->email_verification_pending
            ) {
                return false;
            }

            $user->password = $password;
            $user->password_set_at = CarbonImmutable::now('UTC');
            $user->setRememberToken(Str::random(60));
            $user->save();

            DB::table('password_reset_challenges')
                ->where('tenant_id', $tenant->getKey())
                ->where('user_id', $user->getKey())
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now(), 'updated_at' => now()]);

            return true;
        });
    }

    private function hashToken(string $token): string
    {
        return hash_hmac('sha256', $token, (string) config('app.key'));
    }
}
