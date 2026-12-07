<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Enums\PlatformRole;
use App\Enums\Role;
use App\Jobs\RefundFrozenBookingPayment;
use App\Models\Booking;
use App\Models\BookingChange;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\UserNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PlatformTenantController
{
    public function index(): JsonResponse
    {
        $organizations = [];

        foreach (DB::table('tenant_slug_directory')->orderBy('slug')->get(['tenant_id', 'slug']) as $row) {
            DB::select("select set_config('app.tenant_id', ?, true)", [(string) $row->tenant_id]);
            $tenant = Tenant::query()->find($row->tenant_id);

            if ($tenant === null) {
                continue;
            }

            app()->instance('currentTenant', $tenant);

            $organizations[] = [
                'id' => (int) $tenant->getKey(),
                'name' => $tenant->name,
                'slug' => $row->slug,
                'is_frozen' => $tenant->is_frozen,
                'frozen_at' => $tenant->frozen_at?->toIso8601String(),
                'freeze_reason' => $tenant->freeze_reason,
                'archived_at' => $tenant->archived_at?->toIso8601String(),
                'active_bookings' => Booking::query()
                    ->whereIn('status', [BookingStatus::Pending->value, BookingStatus::Confirmed->value])
                    ->where('starts_at', '>', CarbonImmutable::now('UTC'))
                    ->count(),
            ];
        }

        return response()->json(['data' => $organizations]);
    }

    public function freeze(Request $request, int $tenantId): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $tenant = $this->tenant($tenantId);

        if ($tenant->is_frozen) {
            return response()->json([
                'data' => [
                    'is_frozen' => true,
                    'already_frozen' => true,
                    'bookings_frozen' => 0,
                    'refunds_queued' => 0,
                ],
            ]);
        }

        $bookingIds = [];
        $paymentIds = [];
        DB::transaction(function () use ($tenant, $request, $data, $tenantId, &$bookingIds, &$paymentIds): void {
            DB::select("select set_config('app.tenant_id', ?, true)", [(string) $tenantId]);
            $lockedTenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());
            $lockedTenant->is_frozen = true;
            $lockedTenant->frozen_at = CarbonImmutable::now('UTC');
            $lockedTenant->freeze_reason = $data['reason'];
            $lockedTenant->frozen_by_platform_user_id = $request->user('platform')->getKey();
            $lockedTenant->save();

            app()->instance('currentTenant', $lockedTenant);
            app(UserNotificationService::class)->organizationFrozen($data['reason']);

            $bookings = Booking::query()
                ->whereIn('status', [BookingStatus::Pending, BookingStatus::Confirmed])
                ->where('starts_at', '>', CarbonImmutable::now('UTC'))
                ->lockForUpdate()
                ->get();

            foreach ($bookings as $booking) {
                $booking->status = BookingStatus::Frozen;
                $booking->expires_at = null;
                $booking->save();
                BookingChange::query()->create([
                    'booking_id' => $booking->getKey(),
                    'action' => 'frozen',
                    'from_starts_at' => $booking->starts_at,
                    'reason' => $data['reason'],
                ]);
                $bookingIds[] = (int) $booking->getKey();
            }

            $paymentIds = Payment::query()
                ->where('provider', 'yookassa')
                ->whereIn('status', [
                    PaymentStatus::Pending,
                    PaymentStatus::Held,
                    PaymentStatus::Disputed,
                    PaymentStatus::Released,
                    PaymentStatus::Succeeded,
                ])
                ->whereDoesntHave('payouts', fn ($payouts) => $payouts->where('status', PayoutStatus::Succeeded->value))
                ->lockForUpdate()
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
        });

        foreach ($paymentIds as $paymentId) {
            RefundFrozenBookingPayment::dispatch($paymentId, $tenantId)->afterCommit();
        }

        return response()->json([
            'data' => [
                'is_frozen' => true,
                'already_frozen' => false,
                'bookings_frozen' => count($bookingIds),
                'refunds_queued' => count($paymentIds),
            ],
        ]);
    }

    public function unfreeze(int $tenantId): JsonResponse
    {
        $tenant = $this->tenant($tenantId);

        if ($tenant->archived_at !== null) {
            return response()->json([
                'message' => 'Архивированную организацию нельзя разморозить.',
            ], 409);
        }

        $wasFrozen = DB::transaction(function () use ($tenant, $tenantId): bool {
            DB::select("select set_config('app.tenant_id', ?, true)", [(string) $tenantId]);
            $lockedTenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());

            if ($lockedTenant->archived_at !== null) {
                abort(409, 'Архивированную организацию нельзя разморозить.');
            }

            if (! $lockedTenant->is_frozen) {
                return false;
            }

            $lockedTenant->is_frozen = false;
            $lockedTenant->frozen_at = null;
            $lockedTenant->freeze_reason = null;
            $lockedTenant->frozen_by_platform_user_id = null;
            $lockedTenant->save();
            app()->instance('currentTenant', $lockedTenant);
            app(UserNotificationService::class)->organizationUnfrozen();

            return true;
        });

        return response()->json([
            'data' => [
                'is_frozen' => false,
                'already_unfrozen' => ! $wasFrozen,
            ],
        ]);
    }

    public function archive(Request $request, int $tenantId): JsonResponse
    {
        abort_unless($request->user('platform')?->role === PlatformRole::Superuser, 403);

        $tenant = $this->tenant($tenantId);

        if (! $tenant->is_frozen) {
            return response()->json(['message' => 'Сначала заморозьте организацию.'], 409);
        }

        $tenant->archived_at = CarbonImmutable::now('UTC');
        $tenant->save();

        return response()->json(['data' => ['archived' => true]]);
    }

    public function impersonate(Request $request, int $tenantId): JsonResponse
    {
        $tenant = $this->tenant($tenantId);
        abort_if($tenant->archived_at !== null, 409, 'Архивную организацию нельзя открыть для управления.');

        app()->instance('currentTenant', $tenant);
        $ownerMembership = Membership::query()
            ->where('role', Role::Owner->value)
            ->with('user')
            ->firstOrFail();
        $owner = $ownerMembership->user;
        $previousImpersonationId = $request->session()->pull('platform_impersonation_id');
        if ($previousImpersonationId !== null) {
            DB::table('platform_impersonations')
                ->where('id', $previousImpersonationId)
                ->where('platform_user_id', $request->user('platform')->getKey())
                ->whereNull('ended_at')
                ->update(['ended_at' => CarbonImmutable::now('UTC'), 'updated_at' => now()]);
        }

        $impersonationId = DB::table('platform_impersonations')->insertGetId([
            'platform_user_id' => $request->user('platform')->getKey(),
            'tenant_id' => $tenant->getKey(),
            'owner_user_id' => $owner->getKey(),
            'started_at' => CarbonImmutable::now('UTC'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Auth::guard('web')->login($owner);
        $request->session()->put('platform_impersonation_id', $impersonationId);
        $request->session()->regenerate();

        return response()->json([
            'data' => [
                'tenant_slug' => $tenant->slug,
                'management_url' => '/t/'.$tenant->slug.'/manage',
            ],
        ]);
    }

    public function stopImpersonation(Request $request): JsonResponse
    {
        $impersonationId = $request->session()->pull('platform_impersonation_id');

        if ($impersonationId !== null) {
            DB::table('platform_impersonations')
                ->where('id', $impersonationId)
                ->where('platform_user_id', $request->user('platform')->getKey())
                ->whereNull('ended_at')
                ->update(['ended_at' => CarbonImmutable::now('UTC'), 'updated_at' => now()]);
        }

        Auth::guard('web')->logout();
        $request->session()->regenerate();

        return response()->json(['data' => ['impersonating' => false]]);
    }

    private function tenant(int $tenantId): Tenant
    {
        DB::select("select set_config('app.tenant_id', ?, true)", [(string) $tenantId]);

        return Tenant::query()->findOrFail($tenantId);
    }
}
