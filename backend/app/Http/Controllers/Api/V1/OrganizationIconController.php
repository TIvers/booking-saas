<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Models\Membership;
use App\Models\Tenant;
use App\Services\DirectoryTags;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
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
                'slogan' => \is_string($tenant->settings['slogan'] ?? null)
                    ? $tenant->settings['slogan']
                    : null,
                'icon_url' => $hasValidIconId
                    && Storage::disk('local')->exists($this->iconPath($tenant, $iconId))
                    ? $this->iconUrl($tenant, $iconId)
                    : null,
                'directory_tags' => DirectoryTags::normalize(
                    \is_array($tenant->settings['directory_tags'] ?? null)
                        ? $tenant->settings['directory_tags']
                        : null,
                ),
                'directory_tag_options' => DirectoryTags::options(),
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
                    'slogan' => \is_string($settings['slogan'] ?? null)
                        ? $settings['slogan']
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
                'slogan' => $storedIcon['slogan'],
            ],
        ], Response::HTTP_CREATED);
    }

    public function updateDescription(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);
        $rules = [
            'description' => ['sometimes', 'present', 'nullable', 'string', 'max:500'],
            'slogan' => ['sometimes', 'present', 'nullable', 'string', 'max:35'],
            'directory_tags' => ['sometimes', 'array:'.implode(',', array_keys(DirectoryTags::options()))],
        ];
        foreach (DirectoryTags::options() as $key => $category) {
            $rules["directory_tags.{$key}"] = ['sometimes', 'array', 'max:3'];
            $rules["directory_tags.{$key}.*"] = ['string', Rule::in(array_keys($category['options']))];
        }
        $data = $request->validate($rules);
        $description = array_key_exists('description', $data)
            ? trim((string) ($data['description'] ?? ''))
            : null;
        $slogan = array_key_exists('slogan', $data)
            ? trim((string) ($data['slogan'] ?? ''))
            : null;

        $savedSettings = DB::transaction(function () use ($tenant, $description, $slogan, $data): array {
            $lockedTenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());
            $settings = $lockedTenant->settings ?? [];
            if ($description !== null) {
                if ($description === '') {
                    unset($settings['description']);
                } else {
                    $settings['description'] = $description;
                }
            }
            if ($slogan !== null) {
                if ($slogan === '') {
                    unset($settings['slogan']);
                } else {
                    $settings['slogan'] = $slogan;
                }
            }
            if (array_key_exists('directory_tags', $data)) {
                $settings['directory_tags'] = DirectoryTags::normalize($data['directory_tags']);
            }
            $lockedTenant->settings = $settings;
            $lockedTenant->save();

            return $settings;
        });

        return response()->json(['data' => [
            'description' => $savedSettings['description'] ?? null,
            'slogan' => $savedSettings['slogan'] ?? null,
            'directory_tags' => DirectoryTags::normalize(
                \is_array($savedSettings['directory_tags'] ?? null)
                    ? $savedSettings['directory_tags']
                    : null,
            ),
            'directory_tag_options' => DirectoryTags::options(),
        ]]);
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
                'slogan' => \is_string($tenant->settings['slogan'] ?? null)
                    ? $tenant->settings['slogan']
                    : null,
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
