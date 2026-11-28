<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\PlatformRole;
use App\Models\PlatformUser;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PlatformOperatorController
{
    public function index(): JsonResponse
    {
        $operators = PlatformUser::query()
            ->where('role', PlatformRole::Operator->value)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'disabled_at', 'created_at']);

        return response()->json(['data' => $operators]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user('platform')?->role === PlatformRole::Superuser, 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:platform_users,email'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);

        try {
            $operator = PlatformUser::query()->create([
                'name' => $data['name'],
                'email' => mb_strtolower(trim($data['email'])),
                'password' => Hash::make($data['password']),
                'role' => PlatformRole::Operator,
                'created_by' => $request->user('platform')->getKey(),
            ]);
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? (string) $exception->getCode()) !== '23505') {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'email' => ['Этот email уже используется платформенным аккаунтом.'],
            ]);
        }

        return response()->json([
            'data' => [
                'user' => [
                    'id' => (int) $operator->getKey(),
                    'name' => $operator->name,
                    'email' => $operator->email,
                    'role' => $operator->role->value,
                ],
            ],
        ], 201);
    }

    public function disable(Request $request, PlatformUser $operator): JsonResponse
    {
        abort_unless($request->user('platform')?->role === PlatformRole::Superuser, 403);
        abort_if($operator->role !== PlatformRole::Operator, 404);

        $operator->disabled_at = now();
        $operator->save();

        return response()->json(['data' => ['disabled' => true]]);
    }
}
