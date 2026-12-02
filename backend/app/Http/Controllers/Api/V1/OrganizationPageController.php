<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Models\Membership;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrganizationPageController
{
    private const THEMES = ['standard', 'editorial', 'dark-bento', 'friendly', 'brutal'];

    private const BLOCK_TYPES = ['heading', 'text', 'image', 'button', 'services', 'divider'];

    private const BUTTON_DESTINATIONS = ['booking', 'home', 'reviews'];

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
        $publicPage = $this->ensureDraftCollection($tenant);
        $published = $publicPage['published'] ?? null;

        return response()->json([
            'data' => [
                'drafts' => $publicPage['drafts'],
                'published_at' => $published['published_at'] ?? null,
                'is_published' => $published !== null,
            ],
        ]);
    }

    public function createDraft(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);
        $data = $request->validate([
            'source_draft_id' => ['required', 'uuid'],
        ]);

        $publicPage = $this->updatePublicPage(
            $tenant,
            function (array $current) use ($tenant, $data): array {
                $current = $this->normaliseDraftCollection($current, $tenant);
                $drafts = $current['drafts'];

                if (count($drafts) >= 3) {
                    throw ValidationException::withMessages([
                        'drafts' => ['Можно сохранить не более трёх черновиков.'],
                    ]);
                }

                $sourceIndex = $this->findDraftIndex($drafts, $data['source_draft_id']);
                abort_if($sourceIndex === null, 404);

                $existingNames = array_column($drafts, 'name');
                $number = count($drafts) + 1;
                while (in_array("Черновик {$number}", $existingNames, true)) {
                    $number++;
                }

                $source = $drafts[$sourceIndex];
                $now = now()->toIso8601String();
                $draft = [
                    'id' => (string) Str::uuid(),
                    'name' => "Черновик {$number}",
                    'theme' => $source['theme'],
                    'blocks' => $source['blocks'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                array_unshift($drafts, $draft);
                $current['drafts'] = $drafts;

                return $current;
            },
        );

        return response()->json([
            'data' => [
                'draft' => $publicPage['drafts'][0],
                'drafts' => $publicPage['drafts'],
                'published_at' => $publicPage['published']['published_at'] ?? null,
                'is_published' => isset($publicPage['published']),
            ],
        ], 201);
    }

    public function saveDraft(Request $request, string $draftId): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
        ]);
        $page = $this->validatedPage($request);

        $publicPage = $this->updatePublicPage(
            $tenant,
            function (array $current) use ($tenant, $page, $data, $draftId): array {
                $current = $this->normaliseDraftCollection($current, $tenant);
                $draftIndex = $this->findDraftIndex($current['drafts'], $draftId);
                abort_if($draftIndex === null, 404);

                $existingDraft = $current['drafts'][$draftIndex];
                $current['drafts'][$draftIndex] = [
                    'id' => $draftId,
                    'name' => trim($data['name']),
                    ...$page,
                    'created_at' => $existingDraft['created_at'],
                    'updated_at' => now()->toIso8601String(),
                ];

                return $current;
            },
        );
        $draftIndex = $this->findDraftIndex($publicPage['drafts'], $draftId);
        abort_if($draftIndex === null, 404);

        return response()->json([
            'data' => [
                'draft' => $publicPage['drafts'][$draftIndex],
                'drafts' => $publicPage['drafts'],
                'published_at' => $publicPage['published']['published_at'] ?? null,
                'is_published' => isset($publicPage['published']),
            ],
        ]);
    }

    public function deleteDraft(Request $request, string $draftId): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);

        $publicPage = $this->updatePublicPage(
            $tenant,
            function (array $current) use ($tenant, $draftId): array {
                $current = $this->normaliseDraftCollection($current, $tenant);
                $draftIndex = $this->findDraftIndex($current['drafts'], $draftId);
                abort_if($draftIndex === null, 404);

                if (count($current['drafts']) <= 1) {
                    throw ValidationException::withMessages([
                        'drafts' => ['Нельзя удалить последний черновик.'],
                    ]);
                }

                array_splice($current['drafts'], $draftIndex, 1);

                return $current;
            },
        );

        return response()->json([
            'data' => [
                'drafts' => $publicPage['drafts'],
                'published_at' => $publicPage['published']['published_at'] ?? null,
                'is_published' => isset($publicPage['published']),
            ],
        ]);
    }

    public function publish(Request $request, string $draftId): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);

        $publicPage = $this->updatePublicPage(
            $tenant,
            function (array $current) use ($tenant, $draftId): array {
                $current = $this->normaliseDraftCollection($current, $tenant);
                $draftIndex = $this->findDraftIndex($current['drafts'], $draftId);
                abort_if($draftIndex === null, 404);
                $draft = $current['drafts'][$draftIndex];
                $current['published'] = [
                    'draft_id' => $draft['id'],
                    'draft_name' => $draft['name'],
                    'theme' => $draft['theme'],
                    'blocks' => $draft['blocks'],
                    'published_at' => now()->toIso8601String(),
                ];

                return $current;
            },
        );
        $draftIndex = $this->findDraftIndex($publicPage['drafts'], $draftId);
        abort_if($draftIndex === null, 404);

        return response()->json([
            'data' => [
                'draft' => $publicPage['drafts'][$draftIndex],
                'drafts' => $publicPage['drafts'],
                'published_at' => $publicPage['published']['published_at'],
                'is_published' => true,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function ensureDraftCollection(Tenant $tenant): array
    {
        $publicPage = $tenant->settings['public_page'] ?? [];
        if (
            isset($publicPage['drafts'])
            && is_array($publicPage['drafts'])
            && $publicPage['drafts'] !== []
            && ! array_key_exists('draft', $publicPage)
        ) {
            return $publicPage;
        }

        return $this->updatePublicPage(
            $tenant,
            fn (array $current): array => $this->normaliseDraftCollection($current, $tenant),
        );
    }

    /**
     * @param  array<string, mixed>  $publicPage
     * @return array<string, mixed>
     */
    private function normaliseDraftCollection(array $publicPage, Tenant $tenant): array
    {
        $drafts = $publicPage['drafts'] ?? [];
        if (! is_array($drafts) || $drafts === []) {
            $page = is_array($publicPage['draft'] ?? null)
                ? $publicPage['draft']
                : $this->defaultPage($tenant);
            $now = now()->toIso8601String();
            $drafts = [[
                'id' => (string) Str::uuid(),
                'name' => 'Черновик 1',
                'theme' => $page['theme'] ?? 'standard',
                'blocks' => $page['blocks'] ?? $this->defaultPage($tenant)['blocks'],
                'created_at' => $now,
                'updated_at' => $now,
            ]];
        }

        unset($publicPage['draft']);
        $publicPage['drafts'] = array_values($drafts);

        return $publicPage;
    }

    /**
     * @param  array<int, array<string, mixed>>  $drafts
     */
    private function findDraftIndex(array $drafts, string $draftId): ?int
    {
        foreach ($drafts as $index => $draft) {
            if (($draft['id'] ?? null) === $draftId) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @return array{theme: string, blocks: array<int, array<string, mixed>>}
     */
    private function validatedPage(Request $request): array
    {
        $page = $request->validate([
            'theme' => ['required', 'string', Rule::in(self::THEMES)],
            'blocks' => ['required', 'array', 'max:30'],
            'blocks.*' => ['required', 'array:id,type,title,body,url,destination,label,align'],
            'blocks.*.id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/D'],
            'blocks.*.type' => ['required', 'string', Rule::in(self::BLOCK_TYPES)],
            'blocks.*.title' => ['nullable', 'string', 'max:120'],
            'blocks.*.body' => ['nullable', 'string', 'max:5000'],
            'blocks.*.url' => ['nullable', 'url', 'max:2048'],
            'blocks.*.destination' => ['nullable', Rule::in(self::BUTTON_DESTINATIONS)],
            'blocks.*.label' => ['nullable', 'string', 'max:80'],
            'blocks.*.align' => ['nullable', Rule::in(['left', 'center'])],
        ]);

        foreach ($page['blocks'] as $index => $block) {
            if ($block['type'] === 'button') {
                if (! empty($block['url'])) {
                    throw ValidationException::withMessages([
                        "blocks.{$index}.url" => ['Для кнопки выберите страницу организации вместо внешней ссылки.'],
                    ]);
                }

                $page['blocks'][$index]['url'] = null;
                $page['blocks'][$index]['destination'] = $block['destination'] ?? 'booking';
            }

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
