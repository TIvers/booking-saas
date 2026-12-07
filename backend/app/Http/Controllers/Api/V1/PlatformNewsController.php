<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Models\PlatformNews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlatformNewsController
{
    public function index(): JsonResponse
    {
        $news = PlatformNews::query()
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now())
            ->latest('published_at')
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json(['data' => $news->map(fn (PlatformNews $article): array => $this->payload($article))->all()]);
    }

    public function show(int $articleId): JsonResponse
    {
        $article = PlatformNews::query()
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now())
            ->findOrFail($articleId);

        return response()->json(['data' => $this->payload($article)]);
    }

    public function manageIndex(): JsonResponse
    {
        $news = PlatformNews::query()
            ->latest('created_at')
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json(['data' => $news->map(fn (PlatformNews $article): array => $this->payload($article))->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:180'],
            'body' => ['required', 'string', 'min:3', 'max:10000'],
            'published' => ['required', 'boolean'],
        ]);
        $article = PlatformNews::query()->create([
            'author_platform_user_id' => $request->user('platform')->getAuthIdentifier(),
            'title' => $data['title'],
            'body' => $data['body'],
            'published_at' => $data['published'] ? now() : null,
        ]);

        return response()->json(['data' => $this->payload($article)], 201);
    }

    public function update(Request $request, int $articleId): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:180'],
            'body' => ['required', 'string', 'min:3', 'max:10000'],
            'published' => ['required', 'boolean'],
        ]);
        $article = PlatformNews::query()->findOrFail($articleId);
        $article->title = $data['title'];
        $article->body = $data['body'];
        $article->published_at = $data['published'] ? ($article->published_at ?? now()) : null;
        $article->save();

        return response()->json(['data' => $this->payload($article)], 200);
    }

    public function destroy(int $articleId): JsonResponse
    {
        PlatformNews::query()->findOrFail($articleId)->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    private function payload(PlatformNews $article): array
    {
        return [
            'id' => (int) $article->getKey(),
            'title' => $article->title,
            'body' => $article->body,
            'published_at' => $article->published_at?->toIso8601String(),
            'created_at' => $article->created_at?->toIso8601String(),
        ];
    }
}
