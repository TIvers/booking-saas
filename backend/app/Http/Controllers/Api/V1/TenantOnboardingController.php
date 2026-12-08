<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\AccountType;
use App\Enums\BookingTemplate;
use App\Enums\Role;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Auth\EmailVerificationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class TenantOnboardingController
{
    public function slugSuggestions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);
        $base = rtrim(substr(Str::slug($data['name']), 0, 63), '-') ?: 'organization';
        $baseAvailable = ! DB::table('tenant_slug_directory')->where('slug', $base)->exists();
        $suggestions = [];

        if (! $baseAvailable) {
            $suffixes = ['-online', '-booking', '-studio'];
            for ($number = 2; $number <= 100; $number++) {
                $suffixes[] = '-'.$number;
            }

            $candidates = [];
            foreach ($suffixes as $suffix) {
                $prefix = rtrim(substr($base, 0, 63 - strlen($suffix)), '-');
                $candidates[] = $prefix.$suffix;
            }
            $taken = DB::table('tenant_slug_directory')
                ->whereIn('slug', $candidates)
                ->pluck('slug')
                ->all();

            foreach ($candidates as $candidate) {
                if (! in_array($candidate, $taken, true)) {
                    $suggestions[] = $candidate;
                }
                if (count($suggestions) === 3) {
                    break;
                }
            }
        }

        return response()->json([
            'data' => [
                'slug' => $base,
                'available' => $baseAvailable,
                'suggestions' => $suggestions,
            ],
        ]);
    }

    public function store(Request $request, EmailVerificationService $emailVerification): JsonResponse
    {
        $request->merge([
            'username' => mb_strtolower(trim((string) $request->input('username'))),
            'email' => mb_strtolower(trim((string) $request->input('email'))),
        ]);
        $data = $request->validate([
            'organization_name' => ['required', 'string', 'max:255'],
            'slug' => [
                'required',
                'string',
                'max:63',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                'unique:tenant_slug_directory,slug',
            ],
            'timezone' => ['required', 'timezone'],
            'currency' => ['required', 'string', 'in:RUB,USD,EUR'],
            'booking_template' => ['sometimes', Rule::enum(BookingTemplate::class)],
            'owner_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:18', 'regex:/^\+7 \(\d{3}\) \d{3}-\d{2}-\d{2}$/'],
            'username' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9][a-z0-9_.-]{2,31}$/'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'max:4096', 'confirmed'],
            'verification_channel' => ['sometimes', 'in:code,link'],
        ]);

        try {
            [$tenant, $user] = DB::transaction(function () use ($data): array {
                $tenantId = (int) DB::selectOne(
                    "SELECT nextval(pg_get_serial_sequence('tenants', 'id')) AS id"
                )->id;
                DB::select(
                    "SELECT set_config('app.tenant_id', ?, true)",
                    [(string) $tenantId],
                );

                $now = now();
                DB::table('tenants')->insert([
                    'id' => $tenantId,
                    'name' => $data['organization_name'],
                    'slug' => $data['slug'],
                    'timezone' => $data['timezone'],
                    'currency' => $data['currency'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $tenant = Tenant::query()->findOrFail($tenantId);
                $tenant->settings = [
                    'booking_template' => $data['booking_template'] ?? BookingTemplate::ServiceFirst->value,
                ];
                $tenant->save();
                app()->instance('currentTenant', $tenant);
                DB::table('tenant_slug_directory')->insert([
                    'tenant_id' => $tenantId,
                    'slug' => $data['slug'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $userId = (int) DB::selectOne(
                    "SELECT nextval(pg_get_serial_sequence('users', 'id')) AS id"
                )->id;
                DB::table('users')->insert([
                    'id' => $userId,
                    'name' => $data['owner_name'],
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                    'account_type' => AccountType::Organization->value,
                    'username' => $data['username'],
                    'password' => Hash::make($data['password']),
                    'password_set_at' => $now,
                    'email_verification_pending' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                Membership::query()->create([
                    'user_id' => $userId,
                    'role' => Role::Owner,
                    'username' => $data['username'],
                ]);

                return [
                    $tenant,
                    User::query()->findOrFail($userId),
                ];
            });
        } catch (QueryException $exception) {
            $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();
            $constraint = $exception->errorInfo[2] ?? '';

            if (
                $sqlState === '23505'
                && (
                    str_contains($constraint, 'users_email')
                    || str_contains($constraint, 'email_lower_unique')
                )
            ) {
                throw ValidationException::withMessages([
                    'email' => ['The email address is already registered.'],
                ]);
            }

            if (
                $sqlState === '23505'
                && str_contains($constraint, 'username_lower_unique')
            ) {
                throw ValidationException::withMessages([
                    'username' => ['This login is already in use.'],
                ]);
            }

            if (
                $sqlState === '23505'
                && (
                    str_contains($constraint, 'tenant_slug_directory_slug')
                    || str_contains($constraint, 'tenants_slug')
                )
            ) {
                throw ValidationException::withMessages([
                    'slug' => ['This organization address is already in use.'],
                ]);
            }

            throw $exception;
        } finally {
            app()->forgetInstance('currentTenant');
        }

        $verification = $emailVerification->issue(
            $user,
            $tenant,
            $data['email'],
            'registration',
            $data['verification_channel'] ?? 'link',
        );

        return response()->json([
            'data' => [
                'tenant' => [
                    'id' => $tenant->getKey(),
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'timezone' => $tenant->timezone,
                    'currency' => $tenant->currency,
                    'demo_payments_enabled' => (bool) config('payments.demo_enabled'),
                ],
                'status' => 'verification_required',
                'verification' => $verification,
            ],
        ], Response::HTTP_ACCEPTED);
    }
}
