<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Models\Membership;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrganizationPageController
{
    private const THEMES = ['standard', 'editorial', 'dark-bento', 'friendly', 'brutal'];

    private const BLOCK_TYPES = ['heading', 'text', 'image', 'button', 'services', 'divider'];

    public function show(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $published = $tenant->settings['public_page']['published'] ?? null;
        $page = $published ?? $this->defaultPage($tenant);

        return response()->json([
            'data' => [
                'theme' => $page['theme'],
                'blocks' => $page['blocks'],
                'is_published' => $published !== null,
            ],
        ]);
    }

    public function manage(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);
        $publicPage = $tenant->settings['public_page'] ?? [];
        $draft = $publicPage['draft'] ?? $this->defaultPage($tenant);
        $published = $publicPage['published'] ?? null;

        return response()->json([
            'data' => [
                'draft' => $draft,
                'published_at' => $published['published_at'] ?? null,
                'is_published' => $published !== null,
            ],
        ]);
    }

    public function saveDraft(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);
        $page = $this->validatedPage($request);

        $publicPage = $this->updatePublicPage($tenant, function (array $current) use ($page): array {
            $current['draft'] = $page;

            return $current;
        });

        return response()->json([
            'data' => [
                'draft' => $publicPage['draft'],
                'published_at' => $publicPage['published']['published_at'] ?? null,
                'is_published' => isset($publicPage['published']),
            ],
        ]);
    }

    public function publish(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);

        $publicPage = $this->updatePublicPage($tenant, function (array $current) use ($tenant): array {
            $draft = $current['draft'] ?? $this->defaultPage($tenant);
            $current['draft'] = $draft;
            $current['published'] = [
                ...$draft,
                'published_at' => now()->toIso8601String(),
            ];

            return $current;
        });

        return response()->json([
            'data' => [
                'draft' => $publicPage['draft'] ?? $this->defaultPage($tenant),
                'published_at' => $publicPage['published']['published_at'],
                'is_published' => true,
            ],
        ]);
    }

    /**
     * @return array{theme: string, blocks: array<int, array<string, mixed>>}
     */
    private function validatedPage(Request $request): array
    {
        $page = $request->validate([
            'theme' => ['required', 'string', Rule::in(self::THEMES)],
            'blocks' => ['required', 'array', 'max:30'],
            'blocks.*' => ['required', 'array:id,type,title,body,url,label,align'],
            'blocks.*.id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/D'],
            'blocks.*.type' => ['required', 'string', Rule::in(self::BLOCK_TYPES)],
            'blocks.*.title' => ['nullable', 'string', 'max:120'],
            'blocks.*.body' => ['nullable', 'string', 'max:5000'],
            'blocks.*.url' => ['nullable', 'url', 'max:2048'],
            'blocks.*.label' => ['nullable', 'string', 'max:80'],
            'blocks.*.align' => ['nullable', Rule::in(['left', 'center'])],
        ]);

        foreach ($page['blocks'] as $index => $block) {
            $scheme = isset($block['url']) ? parse_url($block['url'], PHP_URL_SCHEME) : null;
            if ($scheme !== null && ! in_array(strtolower($scheme), ['http', 'https'], true)) {
                throw ValidationException::withMessages([
                    "blocks.{$index}.url" => ['Укажите ссылку, начинающуюся с http:// или https://.'],
                ]);
            }
        }

        return $page;
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $update
     * @return array<string, mixed>
     */
    private function updatePublicPage(Tenant $tenant, callable $update): array
    {
        return DB::transaction(function () use ($tenant, $update): array {
            $lockedTenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());
            $settings = $lockedTenant->settings ?? [];
            $publicPage = $update($settings['public_page'] ?? []);
            $settings['public_page'] = $publicPage;
            $lockedTenant->settings = $settings;
            $lockedTenant->save();

            return $publicPage;
        });
    }

    private function ensureOwner(Request $request, Tenant $tenant): void
    {
        $membership = Membership::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $request->user()?->getAuthIdentifier())
            ->first();

        abort_unless($membership?->role === Role::Owner, 403);
    }

    private function tenant(Request $request): Tenant
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');

        return $tenant;
    }

    /**
     * @return array{theme: string, blocks: array<int, array<string, mixed>>}
     */
    private function defaultPage(Tenant $tenant): array
    {
        $description = $tenant->settings['description'] ?? null;

        return [
            'theme' => 'standard',
            'blocks' => [
                [
                    'id' => 'welcome',
                    'type' => 'heading',
                    'title' => $tenant->name,
                    'body' => is_string($description) && $description !== ''
                        ? $description
                        : 'Познакомьтесь с нашей организацией и выберите удобную услугу.',
                    'url' => null,
                    'label' => null,
                    'align' => 'left',
                ],
                [
                    'id' => 'booking',
                    'type' => 'button',
                    'title' => null,
                    'body' => null,
                    'url' => null,
                    'label' => 'Записаться',
                    'align' => 'left',
                ],
            ],
        ];
    }
}
