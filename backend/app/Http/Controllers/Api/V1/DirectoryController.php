<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Models\Location;
use App\Models\OrganizationReview;
use App\Models\Tenant;
use App\Services\DirectoryTags;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DirectoryController
{
    private const MAP_MARKER_LIMIT = 100;

    public function index(Request $request): JsonResponse
    {
        $filters = DirectoryTags::validateFilters($request->query());
        try {
            $organizations = DB::transaction(function () use ($filters): array {
                $organizations = [];
                $directory = DB::table('tenant_slug_directory')->orderBy('slug')->get(['tenant_id', 'slug']);

                foreach ($directory as $entry) {
                    DB::select(
                        "select set_config('app.tenant_id', ?, true)",
                        [(string) $entry->tenant_id],
                    );
                    $tenant = Tenant::query()
                        ->whereNull('archived_at')
                        ->where('is_frozen', false)
                        ->find($entry->tenant_id);

                    if ($tenant === null) {
                        continue;
                    }

                    app()->instance('currentTenant', $tenant);
                    $directoryTags = DirectoryTags::normalize(
                        \is_array($tenant->settings['directory_tags'] ?? null)
                            ? $tenant->settings['directory_tags']
                            : null,
                    );
                    if (! DirectoryTags::matches($directoryTags, $filters)) {
                        continue;
                    }
                    $rating = OrganizationReview::query()
                        ->selectRaw('COUNT(*) AS count, AVG(rating) AS average')
                        ->first();

                    $organizations[] = [
                        'id' => (int) $tenant->getKey(),
                        'name' => $tenant->name,
                        'slug' => $entry->slug,
                        'description' => \is_string($tenant->settings['description'] ?? null)
                            ? $tenant->settings['description']
                            : null,
                        'icon_url' => $this->iconUrl($entry->slug, $tenant->settings['directory_icon_id'] ?? null),
                        'directory_tags' => $directoryTags,
                        'reviews_count' => (int) ($rating?->count ?? 0),
                        'rating' => $rating?->average === null ? null : round((float) $rating->average, 1),
                    ];
                }

                return $organizations;
            });
        } finally {
            app()->forgetInstance('currentTenant');
        }

        return response()->json(['data' => $organizations]);
    }

    public function filterOptions(): JsonResponse
    {
        return response()->json(['data' => DirectoryTags::options()]);
    }

    public function map(): JsonResponse
    {
        try {
            $organizations = DB::transaction(function (): array {
                $organizations = [];
                $directory = DB::table('tenant_slug_directory')->orderBy('slug')->get(['tenant_id', 'slug']);

                foreach ($directory as $entry) {
                    DB::select(
                        "select set_config('app.tenant_id', ?, true)",
                        [(string) $entry->tenant_id],
                    );
                    $tenant = Tenant::query()
                        ->whereNull('archived_at')
                        ->where('is_frozen', false)
                        ->find($entry->tenant_id);

                    if ($tenant === null) {
                        continue;
                    }

                    app()->instance('currentTenant', $tenant);
                    $locationModels = Location::query()
                        ->where('is_active', true)
                        ->whereNotNull('latitude')
                        ->whereNotNull('longitude')
                        ->orderBy('id')
                        ->get(['id', 'name', 'address', 'latitude', 'longitude']);
                    $locations = [];
                    foreach ($locationModels as $location) {
                        $locations[] = [
                            'id' => (int) $location->getKey(),
                            'name' => $location->name,
                            'address' => $location->address,
                            'latitude' => (float) $location->latitude,
                            'longitude' => (float) $location->longitude,
                        ];
                    }

                    if ($locations === []) {
                        continue;
                    }

                    $organizations[] = [
                        'id' => (int) $tenant->getKey(),
                        'name' => $tenant->name,
                        'slug' => $entry->slug,
                        'description' => \is_string($tenant->settings['description'] ?? null)
                            ? $tenant->settings['description']
                            : null,
                        'icon_url' => $this->iconUrl(
                            $entry->slug,
                            $tenant->settings['directory_icon_id'] ?? null,
                        ),
                        'locations' => $locations,
                    ];
                }

                return $organizations;
            });
        } finally {
            app()->forgetInstance('currentTenant');
        }

        $markers = [];
        foreach ($organizations as $organization) {
            if (count($markers) >= self::MAP_MARKER_LIMIT) {
                break;
            }

            $markers[] = $this->mapMarker($organization, $organization['locations'][0]);
        }

        foreach ($organizations as $organization) {
            foreach (array_slice($organization['locations'], 1) as $location) {
                if (count($markers) >= self::MAP_MARKER_LIMIT) {
                    break 2;
                }

                $markers[] = $this->mapMarker($organization, $location);
            }
        }

        $coverage = $this->majorityCoverage($organizations);

        return response()->json([
            'data' => [
                'organizations_count' => count($organizations),
                'marker_limit' => self::MAP_MARKER_LIMIT,
                'markers' => $markers,
                'coverage' => $coverage,
            ],
        ]);
    }

    public function icon(string $slug): StreamedResponse
    {
        $tenantId = DB::table('tenant_slug_directory')
            ->where('slug', $slug)
            ->value('tenant_id');
        abort_if($tenantId === null, Response::HTTP_NOT_FOUND);

        $icon = DB::transaction(function () use ($tenantId): array {
            DB::select(
                "select set_config('app.tenant_id', ?, true)",
                [(string) $tenantId],
            );
            $tenant = Tenant::query()
                ->whereNull('archived_at')
                ->where('is_frozen', false)
                ->find($tenantId);
            abort_if($tenant === null, Response::HTTP_NOT_FOUND);

            return [
                'id' => $tenant->settings['directory_icon_id'] ?? null,
                'mime_type' => $tenant->settings['directory_icon_mime_type'] ?? null,
                'tenant_id' => (int) $tenant->getKey(),
            ];
        });

        abort_unless(
            \is_string($icon['id'])
            && preg_match('/^[0-9a-f-]{36}$/D', $icon['id']) === 1
            && \in_array($icon['mime_type'], ['image/jpeg', 'image/png', 'image/webp'], true),
            Response::HTTP_NOT_FOUND,
        );
        $path = $this->iconPath($icon['tenant_id'], $icon['id']);
        abort_unless(Storage::disk('local')->exists($path), Response::HTTP_NOT_FOUND);

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('local');

        return $disk->response($path, null, [
            'Content-Type' => $icon['mime_type'],
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /**
     * @param  array{id: int, name: string, slug: string, description: ?string, icon_url: ?string, locations: array<int, array<string, mixed>>}  $organization
     * @param  array<string, mixed>  $location
     * @return array<string, mixed>
     */
    private function mapMarker(array $organization, array $location): array
    {
        return [
            'organization_id' => $organization['id'],
            'organization_name' => $organization['name'],
            'slug' => $organization['slug'],
            'description' => $organization['description'],
            'icon_url' => $organization['icon_url'],
            'location_id' => $location['id'],
            'location_name' => $location['name'],
            'address' => $location['address'],
            'latitude' => $location['latitude'],
            'longitude' => $location['longitude'],
        ];
    }

    /**
     * @param  array<int, array{id: int, name: string, slug: string, description: ?string, icon_url: ?string, locations: array<int, array<string, mixed>>}>  $organizations
     * @return array{latitude: float, longitude: float, radius_meters: int, organizations_in_zone: int, total_organizations: int, percentage: int}|null
     */
    private function majorityCoverage(array $organizations): ?array
    {
        $total = count($organizations);
        if ($total === 0) {
            return null;
        }

        $representatives = array_map(
            static fn (array $organization): array => $organization['locations'][0],
            $organizations,
        );
        $latitude = array_sum(array_column($representatives, 'latitude')) / $total;
        $longitude = array_sum(array_column($representatives, 'longitude')) / $total;
        $distances = array_map(
            fn (array $location): float => $this->distanceInMeters(
                $latitude,
                $longitude,
                $location['latitude'],
                $location['longitude'],
            ),
            $representatives,
        );
        sort($distances);
        $targetCount = (int) ceil($total * 0.8);
        $radius = (int) ceil($distances[$targetCount - 1]);
        $insideCount = count(array_filter($distances, static fn (float $distance): bool => $distance <= $radius));

        return [
            'latitude' => $latitude,
            'longitude' => $longitude,
            'radius_meters' => max($radius, 100),
            'organizations_in_zone' => $insideCount,
            'total_organizations' => $total,
            'percentage' => (int) round($insideCount / $total * 100),
        ];
    }

    private function distanceInMeters(float $latitudeA, float $longitudeA, float $latitudeB, float $longitudeB): float
    {
        $radians = static fn (float $degrees): float => $degrees * M_PI / 180;
        $latitudeDelta = $radians($latitudeB - $latitudeA);
        $longitudeDelta = $radians($longitudeB - $longitudeA);
        $value = sin($latitudeDelta / 2) ** 2
            + cos($radians($latitudeA))
            * cos($radians($latitudeB))
            * sin($longitudeDelta / 2) ** 2;
        $value = min(1.0, max(0.0, $value));

        return 6_371_000 * 2 * atan2(sqrt($value), sqrt(1 - $value));
    }

    private function iconUrl(string $slug, mixed $iconId): ?string
    {
        return \is_string($iconId) && preg_match('/^[0-9a-f-]{36}$/D', $iconId) === 1
            ? "/api/v1/directory/{$slug}/icon?v=".rawurlencode($iconId)
            : null;
    }

    private function iconPath(int $tenantId, string $iconId): string
    {
        return "tenant-icons/{$tenantId}/{$iconId}";
    }
}
