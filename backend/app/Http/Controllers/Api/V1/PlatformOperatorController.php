<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\PlatformRole;
use App\Models\PlatformUser;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlatformOperatorController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user('platform')?->role === PlatformRole::Superuser, 403);

        $operators = PlatformUser::query()
            ->where('role', PlatformRole::Operator->value)
            ->orderBy('name')
            ->get(['id', 'name', 'username', 'disabled_at', 'created_at']);

        return response()->json(['data' => $operators]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user('platform')?->role === PlatformRole::Superuser, 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);
        $password = Str::random(32);
        $operator = null;
        $username = '';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $username = $this->generatedUsername($data['name']);

            try {
                $operator = PlatformUser::query()->create([
                    'name' => $data['name'],
                    'username' => $username,
                    'email' => null,
                    'password' => Hash::make($password),
                    'role' => PlatformRole::Operator,
                    'created_by' => $request->user('platform')->getKey(),
                ]);

                break;
            } catch (QueryException $exception) {
                $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();
                $constraint = $exception->errorInfo[2] ?? '';
                if ($sqlState !== '23505' || ! str_contains($constraint, 'username')) {
                    throw $exception;
                }

                if ($attempt === 4) {
                    throw ValidationException::withMessages([
                        'name' => ['Не удалось создать уникальный логин. Повторите попытку.'],
                    ]);
                }
            }
        }

        if ($operator === null) {
            throw new \LogicException('The platform operator was not created.');
        }

        return response()->json([
            'data' => [
                'user' => [
                    'id' => (int) $operator->getKey(),
                    'name' => $operator->name,
                    'username' => $operator->username,
                    'role' => $operator->role->value,
                ],
                'password' => $password,
            ],
        ], 201)->header('Cache-Control', 'no-store, private');
    }

    public function regeneratePassword(Request $request, PlatformUser $operator): JsonResponse
    {
        abort_unless($request->user('platform')?->role === PlatformRole::Superuser, 403);

        $credentials = DB::transaction(function () use ($operator): array {
            $lockedOperator = PlatformUser::query()
                ->lockForUpdate()
                ->findOrFail($operator->getKey());
            abort_if($lockedOperator->role !== PlatformRole::Operator, 404);
            abort_if(
                $lockedOperator->disabled_at !== null,
                409,
                'Нельзя изменить пароль отключённого оператора.',
            );

            $password = Str::random(32);
            $lockedOperator->password = Hash::make($password);
            $lockedOperator->setRememberToken(Str::random(60));
            $lockedOperator->save();

            return [
                'user' => [
                    'id' => (int) $lockedOperator->getKey(),
                    'name' => $lockedOperator->name,
                    'username' => $lockedOperator->username,
                    'role' => $lockedOperator->role->value,
                ],
                'password' => $password,
            ];
        });

        return response()->json(['data' => $credentials])
            ->header('Cache-Control', 'no-store, private');
    }

    public function disable(Request $request, PlatformUser $operator): JsonResponse
    {
        abort_unless($request->user('platform')?->role === PlatformRole::Superuser, 403);
        abort_if($operator->role !== PlatformRole::Operator, 404);

        $operator->disabled_at = now();
        $operator->save();

        return response()->json(['data' => ['disabled' => true]]);
    }

    private function generatedUsername(string $name): string
    {
        $base = Str::slug($name);
        $base = $base === '' ? 'operator' : substr($base, 0, 25);
        $base = rtrim($base, '-._') ?: 'operator';

        return $base.'-'.Str::lower(Str::random(6));
    }
}
