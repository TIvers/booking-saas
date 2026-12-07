<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Models\Membership;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class OrganizationIconController
{
    public function show(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);
        $iconId = $tenant->settings['directory_icon_id'] ?? null;
        $hasValidIconId = \is_string($iconId)
            && preg_match('/^[0-9a-f-]{36}$/D', $iconId) === 1;

        return response()->json([
            'data' => [
                'description' => \is_string($tenant->settings['description'] ?? null)
                    ? $tenant->settings['description']
                    : null,
                'icon_url' => $hasValidIconId
                    && Storage::disk('local')->exists($this->iconPath($tenant, $iconId))
                    ? $this->iconUrl($tenant, $iconId)
                    : null,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);
        $data = $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $newPath = null;

        try {
            $storedIcon = DB::transaction(function () use ($tenant, $data, &$newPath): array {
                $lockedTenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());
                $oldIconId = $lockedTenant->settings['directory_icon_id'] ?? null;
                $iconId = (string) Str::uuid();
                $newPath = $data['image']->storeAs($this->iconDirectory($lockedTenant), $iconId, 'local');
                if ($newPath === false) {
                    abort(500, 'Не удалось сохранить иконку организации.');
                }

                $settings = $lockedTenant->settings ?? [];
                $settings['directory_icon_id'] = $iconId;
                $settings['directory_icon_mime_type'] = $data['image']->getMimeType();
                $lockedTenant->settings = $settings;
                $lockedTenant->save();

                return [
                    'id' => $iconId,
                    'old_id' => is_string($oldIconId) ? $oldIconId : null,
                    'description' => \is_string($settings['description'] ?? null)
                        ? $settings['description']
                        : null,
                ];
            });
        } catch (Throwable $exception) {
            if (is_string($newPath)) {
                Storage::disk('local')->delete($newPath);
            }

            throw $exception;
        }

        $iconId = $storedIcon['id'];
        $oldIconId = $storedIcon['old_id'];
        if (
            $oldIconId !== null
            && $oldIconId !== $iconId
            && Storage::disk('local')->exists($this->iconPath($tenant, $oldIconId))
            && ! Storage::disk('local')->delete($this->iconPath($tenant, $oldIconId))
        ) {
            Log::warning('Unable to remove the replaced organization icon.', [
                'tenant_id' => $tenant->getKey(),
            ]);
        }

        return response()->json([
            'data' => [
                'description' => $storedIcon['description'],
                'icon_url' => $this->iconUrl($tenant, $iconId),
            ],
        ], Response::HTTP_CREATED);
    }

    public function updateDescription(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);
        $data = $request->validate([
            'description' => ['present', 'nullable', 'string', 'max:500'],
        ]);
        $description = trim((string) ($data['description'] ?? ''));

        $savedDescription = DB::transaction(function () use ($tenant, $description): ?string {
            $lockedTenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());
            $settings = $lockedTenant->settings ?? [];
            if ($description === '') {
                unset($settings['description']);
            } else {
                $settings['description'] = $description;
            }
            $lockedTenant->settings = $settings;
            $lockedTenant->save();

            return $description === '' ? null : $description;
        });

        return response()->json(['data' => ['description' => $savedDescription]]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);

        $oldIconId = DB::transaction(function () use ($tenant): ?string {
            $lockedTenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());
            $settings = $lockedTenant->settings ?? [];
            $iconId = $settings['directory_icon_id'] ?? null;
            unset($settings['directory_icon_id'], $settings['directory_icon_mime_type']);
            $lockedTenant->settings = $settings;
            $lockedTenant->save();

            return \is_string($iconId) && preg_match('/^[0-9a-f-]{36}$/D', $iconId) === 1
                ? $iconId
                : null;
        });

        if (
            $oldIconId !== null
            && Storage::disk('local')->exists($this->iconPath($tenant, $oldIconId))
            && ! Storage::disk('local')->delete($this->iconPath($tenant, $oldIconId))
        ) {
            abort(500, 'Не удалось удалить иконку организации.');
        }

        return response()->json([
            'data' => [
                'description' => \is_string($tenant->settings['description'] ?? null)
                    ? $tenant->settings['description']
                    : null,
                'icon_url' => null,
            ],
        ]);
    }

    private function ensureOwner(Request $request, Tenant $tenant): void
    {
        $membership = Membership::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $request->user()?->getAuthIdentifier())
            ->first();

        abort_unless($membership?->role === Role::Owner, Response::HTTP_FORBIDDEN);
    }

    private function tenant(Request $request): Tenant
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');

        return $tenant;
    }

    private function iconDirectory(Tenant $tenant): string
    {
        return "tenant-icons/{$tenant->getKey()}";
    }

    private function iconPath(Tenant $tenant, string $iconId): string
    {
        return $this->iconDirectory($tenant).'/'.$iconId;
    }

    private function iconUrl(Tenant $tenant, string $iconId): string
    {
        return "/api/v1/directory/{$tenant->slug}/icon?v=".rawurlencode($iconId);
    }
}
