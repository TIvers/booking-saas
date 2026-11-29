<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Models\OrganizationReview;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class DirectoryController
{
    public function index(): JsonResponse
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
                    $rating = OrganizationReview::query()
                        ->selectRaw('COUNT(*) AS count, AVG(rating) AS average')
                        ->first();

                    $organizations[] = [
                        'id' => (int) $tenant->getKey(),
                        'name' => $tenant->name,
                        'slug' => $entry->slug,
                        'description' => $tenant->settings['description'] ?? null,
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
}
