<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Models\PlatformReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PlatformReviewController
{
    public function index(): JsonResponse
    {
        $reviews = PlatformReview::query()
            ->latest('created_at')
            ->latest('id')
            ->limit(100)
            ->get();
        $user = Auth::guard('web')->user();
        $userReview = $user === null
            ? null
            : PlatformReview::query()
                ->where('user_id', $user->getAuthIdentifier())
                ->first();

        $summary = PlatformReview::query()
            ->selectRaw('COUNT(*) AS count, AVG(rating) AS average')
            ->first();

        return response()->json([
            'data' => [
                'rating' => $summary?->average === null ? null : round((float) $summary->average, 1),
                'reviews_count' => (int) ($summary?->count ?? 0),
                'authenticated' => $user !== null,
                'user_review' => $userReview === null ? null : $this->reviewPayload($userReview),
                'reviews' => $reviews->map(fn (PlatformReview $review): array => $this->reviewPayload($review))->all(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 401);

        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'body' => ['required', 'string', 'min:3', 'max:5000'],
            'images' => ['sometimes', 'array', 'max:2'],
            'images.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $paths = $this->storeImages($request->file('images', []));
        $oldPaths = [];
        $created = false;

        try {
            $review = DB::transaction(function () use ($data, $user, $paths, &$oldPaths, &$created): PlatformReview {
                $existing = PlatformReview::query()
                    ->where('user_id', $user->getAuthIdentifier())
                    ->lockForUpdate()
                    ->first();

                $oldPaths = $existing?->images ?? [];
                $created = $existing === null;
                $review = $existing ?? new PlatformReview;
                $review->fill([
                    'user_id' => $user->getAuthIdentifier(),
                    'author_name' => $user->name,
                    'rating' => $data['rating'],
                    'body' => $data['body'],
                    'images' => $paths === [] ? $oldPaths : $paths,
                ]);
                $review->save();

                return $review;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($paths);
            throw $exception;
        }

        if ($paths !== []) {
            Storage::disk('local')->delete($oldPaths);
        }

        return response()->json(['data' => $this->reviewPayload($review)], $created ? 201 : 200);
    }

    public function image(int $reviewId, int $imageIndex): StreamedResponse
    {
        $review = PlatformReview::query()->findOrFail($reviewId);
        abort_unless(isset($review->images[$imageIndex]), 404);

        return Storage::disk('local')->response($review->images[$imageIndex]);
    }

    private function reviewPayload(PlatformReview $review): array
    {
        return [
            'id' => (int) $review->getKey(),
            'author_name' => $review->author_name,
            'rating' => $review->rating,
            'body' => $review->body,
            'created_at' => $review->created_at?->toIso8601String(),
            'images' => array_map(
                fn (int $index): string => '/api/v1/platform-reviews/'.$review->getKey().'/images/'.$index,
                array_keys($review->images ?? []),
            ),
        ];
    }

    private function storeImages(array $files): array
    {
        $paths = [];

        foreach ($files as $file) {
            $extension = $file->guessExtension();
            $path = $file->storeAs(
                'platform-reviews',
                Str::uuid().($extension === null ? '' : '.'.$extension),
                'local',
            );
            if ($path === false) {
                Storage::disk('local')->delete($paths);
                abort(500, 'Не удалось сохранить изображение отзыва.');
            }
            $paths[] = $path;
        }

        return $paths;
    }
}
