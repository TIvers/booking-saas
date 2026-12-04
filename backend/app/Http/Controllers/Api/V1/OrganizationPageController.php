<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Models\Membership;
use App\Models\Tenant;
use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrganizationPageController
{
    private const THEMES = ['standard', 'editorial', 'dark-bento', 'friendly', 'brutal'];

    private const BLOCK_TYPES = [
        'heading',
        'text',
        'image',
        'button',
        'services',
        'divider',
        'contacts',
        'hours',
        'map',
        'gallery',
    ];

    private const BUTTON_DESTINATIONS = ['booking', 'home', 'reviews'];

    private const PAGE_VARIANTS = ['desktop', 'mobile', 'telegram'];

    private const MAX_IMAGES = 5;

    public function show(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $published = $tenant->settings['public_page']['published'] ?? null;
        $page = $this->normalisePageData($published ?? $this->defaultPage($tenant), $tenant);

        return response()->json([
            'data' => [
                'theme' => $page['theme'],
                'same_layout' => $page['same_layout'],
                'layouts' => $page['layouts'],
                'blocks' => $page['layouts']['desktop'],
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
                'drafts' => array_map(fn (array $draft): array => $this->draftResponse($draft), $publicPage['drafts']),
                'images' => $this->imageAssets($tenant, $publicPage),
                'published_at' => $published['published_at'] ?? null,
                'is_published' => $published !== null,
            ],
        ]);
    }

    public function images(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);
        $publicPage = $tenant->settings['public_page'] ?? [];

        return response()->json([
            'data' => [
                'images' => $this->imageAssets($tenant, $publicPage),
            ],
        ]);
    }

    public function showImage(Request $request, string $imageId): StreamedResponse
    {
        $tenant = $this->tenant($request);
        $path = $this->imagePath($tenant, $imageId);
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Cache-Control' => 'no-cache, must-revalidate',
        ]);
    }

    public function uploadImage(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);
        $data = $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $imageId = DB::transaction(function () use ($tenant, $data): string {
            Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());
            $disk = Storage::disk('local');
            $directory = $this->imageDirectory($tenant);

            if (count($disk->files($directory)) >= self::MAX_IMAGES) {
                throw ValidationException::withMessages([
                    'image' => ['Можно загрузить не более пяти изображений на организацию.'],
                ]);
            }

            $imageId = (string) Str::uuid();
            $path = $data['image']->storeAs($directory, $imageId, 'local');
            if ($path === false) {
                abort(500, 'Не удалось сохранить изображение.');
            }

            return $imageId;
        });

        $publicPage = $tenant->fresh()->settings['public_page'] ?? [];

        return response()->json([
            'data' => [
                'image' => $imageId,
                'images' => $this->imageAssets($tenant, $publicPage),
            ],
        ], 201);
    }

    public function replaceImage(Request $request, string $imageId): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);
        $data = $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        DB::transaction(function () use ($tenant, $imageId, $data): void {
            Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());
            $path = $this->imagePath($tenant, $imageId);
            abort_unless(Storage::disk('local')->exists($path), 404);

            if ($data['image']->storeAs($this->imageDirectory($tenant), $imageId, 'local') === false) {
                abort(500, 'Не удалось заменить изображение.');
            }
        });

        $publicPage = $tenant->fresh()->settings['public_page'] ?? [];

        return response()->json([
            'data' => [
                'images' => $this->imageAssets($tenant, $publicPage),
            ],
        ]);
    }

    public function deleteImage(Request $request, string $imageId): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->ensureOwner($request, $tenant);

        $publicPage = DB::transaction(function () use ($tenant, $imageId): array {
            $lockedTenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());
            $publicPage = $lockedTenant->settings['public_page'] ?? [];
            $path = $this->imagePath($tenant, $imageId);
            abort_unless(Storage::disk('local')->exists($path), 404);

            if ($this->imageIsReferenced($publicPage, $imageId)) {
                throw ValidationException::withMessages([
                    'image' => ['Сначала удалите это изображение из всех черновиков и опубликованной страницы.'],
                ]);
            }

            if (! Storage::disk('local')->delete($path)) {
                abort(500, 'Не удалось удалить изображение.');
            }

            return $publicPage;
        });

        return response()->json([
            'data' => [
                'images' => $this->imageAssets($tenant, $publicPage),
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
                    'same_layout' => $source['same_layout'],
                    'layouts' => $source['layouts'],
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
                'draft' => $this->draftResponse($publicPage['drafts'][0]),
                'drafts' => array_map(fn (array $draft): array => $this->draftResponse($draft), $publicPage['drafts']),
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
        $page = $this->validatedPage($request, $tenant);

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
                'draft' => $this->draftResponse($publicPage['drafts'][$draftIndex]),
                'drafts' => array_map(fn (array $draft): array => $this->draftResponse($draft), $publicPage['drafts']),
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
                'drafts' => array_map(fn (array $draft): array => $this->draftResponse($draft), $publicPage['drafts']),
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
                    'same_layout' => $draft['same_layout'],
                    'layouts' => $draft['layouts'],
                    'published_at' => now()->toIso8601String(),
                ];

                return $current;
            },
        );
        $draftIndex = $this->findDraftIndex($publicPage['drafts'], $draftId);
        abort_if($draftIndex === null, 404);

        return response()->json([
            'data' => [
                'draft' => $this->draftResponse($publicPage['drafts'][$draftIndex]),
                'drafts' => array_map(fn (array $draft): array => $this->draftResponse($draft), $publicPage['drafts']),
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
            && ! $this->needsPageNormalization($publicPage)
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
            $drafts = [array_merge($this->normalisePageData($page, $tenant), [
                'id' => (string) Str::uuid(),
                'name' => 'Черновик 1',
                'created_at' => $now,
                'updated_at' => $now,
            ])];
        } else {
            $drafts = array_map(
                fn (array $draft): array => $this->normalisePageData($draft, $tenant),
                $drafts,
            );
        }

        if (is_array($publicPage['published'] ?? null)) {
            $publicPage['published'] = $this->normalisePageData($publicPage['published'], $tenant);
        }

        unset($publicPage['draft']);
        $publicPage['drafts'] = array_values($drafts);

        return $publicPage;
    }

    /**
     * @param  array<string, mixed>  $publicPage
     */
    private function needsPageNormalization(array $publicPage): bool
    {
        if (array_key_exists('draft', $publicPage)) {
            return true;
        }

        foreach ($publicPage['drafts'] as $draft) {
            if (
                ! is_array($draft)
                || isset($draft['blocks'])
                || ! is_bool($draft['same_layout'] ?? null)
            ) {
                return true;
            }
            foreach (self::PAGE_VARIANTS as $variant) {
                if (! is_array($draft['layouts'][$variant] ?? null)) {
                    return true;
                }
            }
        }

        $published = $publicPage['published'] ?? null;
        if (is_array($published)) {
            if (isset($published['blocks']) || ! is_bool($published['same_layout'] ?? null)) {
                return true;
            }
            foreach (self::PAGE_VARIANTS as $variant) {
                if (! is_array($published['layouts'][$variant] ?? null)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private function normalisePageData(array $page, Tenant $tenant): array
    {
        $defaults = $this->defaultPage($tenant);
        $storedLayouts = is_array($page['layouts'] ?? null) ? $page['layouts'] : [];
        $desktopBlocks = $storedLayouts['desktop'] ?? $page['blocks'] ?? $defaults['blocks'];
        if (! is_array($desktopBlocks)) {
            $desktopBlocks = $defaults['blocks'];
        }

        $layouts = [];
        foreach (self::PAGE_VARIANTS as $variant) {
            $blocks = $storedLayouts[$variant] ?? $desktopBlocks;
            if (! is_array($blocks)) {
                $blocks = $desktopBlocks;
            }

            $layouts[$variant] = [];
            foreach ($blocks as $block) {
                if (! is_array($block)) {
                    continue;
                }

                $block['position'] = in_array($block['position'] ?? null, ['left', 'right', 'full'], true)
                    ? $block['position']
                    : 'full';
                if (($block['type'] ?? null) === 'button') {
                    $block['url'] = null;
                    $block['destination'] = in_array(
                        $block['destination'] ?? null,
                        self::BUTTON_DESTINATIONS,
                        true,
                    ) ? $block['destination'] : 'booking';
                }
                if (($block['type'] ?? null) === 'gallery') {
                    $block['image_ids'] = is_array($block['image_ids'] ?? null)
                        ? array_values($block['image_ids'])
                        : [];
                }

                $layouts[$variant][] = $block;
            }
            $layouts[$variant] = $this->normaliseLayoutRows($layouts[$variant]);
        }

        unset($page['blocks']);
        $page['theme'] = in_array($page['theme'] ?? null, self::THEMES, true)
            ? $page['theme']
            : 'standard';
        $page['same_layout'] = is_bool($page['same_layout'] ?? null)
            ? $page['same_layout']
            : true;
        if ($page['same_layout']) {
            foreach (['mobile', 'telegram'] as $variant) {
                $layouts[$variant] = $this->synchronizeLayoutArrangement(
                    $layouts['desktop'],
                    $layouts[$variant],
                );
            }
        } else {
            $layouts['telegram'] = $this->synchronizeLayoutArrangement(
                $layouts['mobile'],
                $layouts['telegram'],
            );
        }
        $page['layouts'] = $layouts;

        return $page;
    }

    /**
     * @param  array<int, array<string, mixed>>  $source
     * @param  array<int, array<string, mixed>>  $target
     * @return array<int, array<string, mixed>>
     */
    private function synchronizeLayoutArrangement(array $source, array $target): array
    {
        $source = array_values($source);
        $target = array_values($target);
        $targetById = [];
        foreach ($target as $block) {
            if (is_string($block['id'] ?? null)) {
                $targetById[$block['id']] = $block;
            }
        }

        $hasSharedIds = false;
        foreach ($source as $block) {
            if (is_string($block['id'] ?? null) && array_key_exists($block['id'], $targetById)) {
                $hasSharedIds = true;
                break;
            }
        }
        if (! $hasSharedIds) {
            $synchronized = [];
            foreach ($source as $index => $sourceBlock) {
                if (! array_key_exists($index, $target)) {
                    break;
                }

                $block = $target[$index];
                $block['position'] = $sourceBlock['position'] ?? 'full';
                $block['row_id'] = $sourceBlock['row_id']
                    ?? (is_string($sourceBlock['id'] ?? null) ? $sourceBlock['id'] : (string) Str::uuid());
                $synchronized[] = $block;
            }

            return array_values([...$synchronized, ...array_slice($target, count($source))]);
        }

        $synchronized = [];
        foreach ($source as $sourceBlock) {
            $id = $sourceBlock['id'] ?? null;
            if (! is_string($id) || ! array_key_exists($id, $targetById)) {
                continue;
            }

            $block = $targetById[$id];
            $block['position'] = $sourceBlock['position'] ?? 'full';
            $block['row_id'] = $sourceBlock['row_id'] ?? $id;
            $synchronized[] = $block;
            unset($targetById[$id]);
        }

        foreach ($target as $block) {
            $id = $block['id'] ?? null;
            if (is_string($id) && array_key_exists($id, $targetById)) {
                $synchronized[] = $targetById[$id];
                unset($targetById[$id]);
            }
        }

        return array_values($synchronized);
    }

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<int, array<string, mixed>>
     */
    private function normaliseLayoutRows(array $blocks): array
    {
        $blocks = array_values($blocks);

        foreach ($blocks as $index => $block) {
            $rowId = $block['row_id'] ?? null;
            if (is_string($rowId) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $rowId) === 1) {
                continue;
            }

            $blocks[$index]['row_id'] = is_string($block['id'] ?? null)
                ? $block['id']
                : (string) Str::uuid();
        }

        return $blocks;
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    private function draftResponse(array $draft): array
    {
        return [
            ...$draft,
            'blocks' => $draft['layouts']['desktop'],
        ];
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
     * @return array{theme: string, same_layout: bool, layouts: array<string, array<int, array<string, mixed>>>}
     */
    private function validatedPage(Request $request, Tenant $tenant): array
    {
        $legacyPayload = ! $request->has('layouts') && is_array($request->input('blocks'));
        $sameLayoutWasProvided = array_key_exists('same_layout', $request->all());
        if ($legacyPayload) {
            $legacyBlocks = $request->input('blocks');
            $request->merge([
                'layouts' => array_fill_keys(self::PAGE_VARIANTS, $legacyBlocks),
            ]);
        }

        $imageExists = function (string $attribute, mixed $value, Closure $fail) use ($tenant): void {
            if (
                is_string($value)
                && Str::isUuid($value)
                && ! Storage::disk('local')->exists($this->imagePath($tenant, $value))
            ) {
                $fail('Выберите изображение из медиатеки организации.');
            }
        };
        try {
            $page = $request->validate([
                'theme' => ['required', 'string', Rule::in(self::THEMES)],
                'same_layout' => ['sometimes', 'boolean'],
                'layouts' => ['required', 'array:desktop,mobile,telegram'],
                'layouts.desktop' => ['required', 'array', 'max:30'],
                'layouts.mobile' => ['required', 'array', 'max:30'],
                'layouts.telegram' => ['required', 'array', 'max:30'],
                'layouts.*.*' => [
                    'required',
                    'array:id,type,title,body,url,destination,label,align,position,row_id,hours_mode,image_id,image_ids,phone,email,address,location_ids',
                ],
                'layouts.*.*.id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/D'],
                'layouts.*.*.row_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/D'],
                'layouts.*.*.type' => ['required', 'string', Rule::in(self::BLOCK_TYPES)],
                'layouts.*.*.title' => ['nullable', 'string', 'max:120'],
                'layouts.*.*.body' => ['nullable', 'string', 'max:5000'],
                'layouts.*.*.url' => ['nullable', 'url', 'max:2048'],
                'layouts.*.*.destination' => ['nullable', Rule::in(self::BUTTON_DESTINATIONS)],
                'layouts.*.*.align' => ['nullable', Rule::in(['left', 'center'])],
                'layouts.*.*.position' => ['nullable', Rule::in(['left', 'right', 'full'])],
                'layouts.*.*.hours_mode' => ['nullable', Rule::in(['manual', 'weekdays_weekends', 'today_tomorrow'])],
                'layouts.*.*.image_id' => ['nullable', 'uuid', $imageExists],
                'layouts.*.*.image_ids' => ['sometimes', 'array', 'max:'.self::MAX_IMAGES],
                'layouts.*.*.image_ids.*' => ['required', 'uuid', $imageExists],
                'layouts.*.*.phone' => ['nullable', 'string', 'max:40'],
                'layouts.*.*.email' => ['nullable', 'email', 'max:254'],
                'layouts.*.*.address' => ['nullable', 'string', 'max:500'],
                'layouts.*.*.location_ids' => ['sometimes', 'nullable', 'array', 'max:50'],
                'layouts.*.*.location_ids.*' => [
                    'required',
                    'integer',
                    Rule::exists('locations', 'id')->where('tenant_id', $tenant->getKey()),
                ],
                'layouts.*.*.label' => ['nullable', 'string', 'max:80'],
            ]);
        } catch (ValidationException $exception) {
            if (! $legacyPayload) {
                throw $exception;
            }

            $errors = [];
            foreach ($exception->errors() as $key => $messages) {
                if (str_starts_with($key, 'layouts.')) {
                    if (! str_starts_with($key, 'layouts.desktop')) {
                        continue;
                    }
                    $key = (string) preg_replace('/^layouts\.desktop/', 'blocks', $key);
                }
                $errors[$key] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }

        $page['same_layout'] = $page['same_layout'] ?? true;
        if (! $sameLayoutWasProvided) {
            foreach (['mobile', 'telegram'] as $variant) {
                $page['layouts'][$variant] = $this->synchronizeLayoutArrangement(
                    $page['layouts']['desktop'],
                    $page['layouts'][$variant],
                );
            }
        } elseif (! $page['same_layout']) {
            $page['layouts']['telegram'] = $this->synchronizeLayoutArrangement(
                $page['layouts']['mobile'],
                $page['layouts']['telegram'],
            );
        }

        foreach ($page['layouts'] as $variant => $blocks) {
            foreach ($blocks as $index => $block) {
                if ($block['type'] === 'button') {
                    if (! empty($block['url'])) {
                        throw ValidationException::withMessages([
                            $this->pageValidationErrorKey(
                                $legacyPayload,
                                "layouts.{$variant}.{$index}.url",
                            ) => ['Для кнопки выберите страницу организации вместо внешней ссылки.'],
                        ]);
                    }

                    $page['layouts'][$variant][$index]['url'] = null;
                    $page['layouts'][$variant][$index]['destination'] = $block['destination'] ?? 'booking';
                }

                if ($block['type'] === 'image' && isset($block['image_id'])) {
                    $page['layouts'][$variant][$index]['url'] = null;
                }

                if ($block['type'] === 'gallery') {
                    $page['layouts'][$variant][$index]['image_ids'] = array_values(array_unique($block['image_ids'] ?? []));
                }

                if ($block['type'] === 'map' && isset($block['location_ids'])) {
                    $page['layouts'][$variant][$index]['location_ids'] = array_values(array_unique($block['location_ids']));
                }

                $page['layouts'][$variant][$index]['position'] = $block['position'] ?? 'full';
                $scheme = isset($block['url']) ? parse_url($block['url'], PHP_URL_SCHEME) : null;
                if ($scheme !== null && ! in_array(strtolower($scheme), ['http', 'https'], true)) {
                    throw ValidationException::withMessages([
                        $this->pageValidationErrorKey(
                            $legacyPayload,
                            "layouts.{$variant}.{$index}.url",
                        ) => ['Укажите ссылку, начинающуюся с http:// или https://.'],
                    ]);
                }
            }
            $page['layouts'][$variant] = $this->normaliseLayoutRows($page['layouts'][$variant]);
        }

        return $page;
    }

    private function pageValidationErrorKey(bool $legacyPayload, string $key): string
    {
        if (! $legacyPayload) {
            return $key;
        }

        return (string) preg_replace('/^layouts\.desktop/', 'blocks', $key);
    }

    /**
     * @param  array<string, mixed>  $publicPage
     * @return array<int, array{id: string, mime_type: string, in_use: bool}>
     */
    private function imageAssets(Tenant $tenant, array $publicPage): array
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('local');
        $paths = $disk->files($this->imageDirectory($tenant));
        sort($paths);

        return array_map(function (string $path) use ($disk, $publicPage): array {
            $imageId = basename($path);

            return [
                'id' => $imageId,
                'mime_type' => $disk->mimeType($path) ?: 'application/octet-stream',
                'in_use' => $this->imageIsReferenced($publicPage, $imageId),
            ];
        }, $paths);
    }

    /**
     * @param  array<string, mixed>  $publicPage
     */
    private function imageIsReferenced(array $publicPage, string $imageId): bool
    {
        $pages = is_array($publicPage['drafts'] ?? null) ? $publicPage['drafts'] : [];
        if (is_array($publicPage['published'] ?? null)) {
            $pages[] = $publicPage['published'];
        }
        if (is_array($publicPage['draft'] ?? null)) {
            $pages[] = $publicPage['draft'];
        }

        foreach ($pages as $page) {
            if (! is_array($page)) {
                continue;
            }

            $layouts = is_array($page['layouts'] ?? null)
                ? $page['layouts']
                : ['desktop' => $page['blocks'] ?? []];
            foreach ($layouts as $blocks) {
                foreach (is_array($blocks) ? $blocks : [] as $block) {
                    if (! is_array($block)) {
                        continue;
                    }
                    if (($block['image_id'] ?? null) === $imageId) {
                        return true;
                    }
                    if (
                        is_array($block['image_ids'] ?? null)
                        && in_array($imageId, $block['image_ids'], true)
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function imageDirectory(Tenant $tenant): string
    {
        return 'organization-pages/'.$tenant->getKey();
    }

    private function imagePath(Tenant $tenant, string $imageId): string
    {
        abort_unless(Str::isUuid($imageId), 404);

        return $this->imageDirectory($tenant).'/'.$imageId;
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
     * @return array{theme: string, same_layout: bool, blocks: array<int, array<string, mixed>>}
     */
    private function defaultPage(Tenant $tenant): array
    {
        $description = $tenant->settings['description'] ?? null;

        return [
            'theme' => 'standard',
            'same_layout' => true,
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
