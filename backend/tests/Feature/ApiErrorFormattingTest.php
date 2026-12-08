<?php

declare(strict_types=1);

use App\Http\Middleware\FormatApiErrorResponse;
use Illuminate\Http\Request;

it('adds a localized error code to direct API validation responses', function () {
    $request = Request::create('/api/v1/example', 'POST');
    $middleware = new FormatApiErrorResponse;
    $response = $middleware->handle($request, fn () => response()->json([
        'message' => 'The given data was invalid.',
        'errors' => ['email' => ['The email field must be a valid email address.']],
    ], 422));

    expect($response->getStatusCode())->toBe(422)
        ->and(json_decode((string) $response->getContent(), true))->toBe([
            'message' => 'Проверьте правильность заполнения полей. Код ошибки: API-VAL-001.',
            'error_code' => 'API-VAL-001',
            'errors' => [
                'email' => ['Проверьте значение этого поля. Код ошибки: API-VAL-001.'],
            ],
        ]);
});

it('formats errors from API paths that do not match a route', function () {
    $this->getJson('/api/v1/unknown-endpoint')
        ->assertNotFound()
        ->assertJsonPath('error_code', 'API-RES-404')
        ->assertJsonPath(
            'message',
            'Запрошенная страница или запись не найдена. Код ошибки: API-RES-404.',
        );
});

it('preserves localized business messages and adds their shared error code', function () {
    $request = Request::create('/api/v1/example', 'POST');
    $middleware = new FormatApiErrorResponse;
    $response = $middleware->handle($request, fn () => response()->json([
        'message' => 'The selected booking slot is no longer available.',
        'error' => 'slot_already_taken',
    ], 409));

    expect(json_decode((string) $response->getContent(), true))->toBe([
        'message' => 'Выбранное время уже недоступно. Выберите другой свободный слот. Код ошибки: API-BOOKING-001.',
        'error_code' => 'API-BOOKING-001',
        'error' => 'slot_already_taken',
    ]);
});

it('preserves a safe Russian external-service error and assigns its code', function () {
    $request = Request::create('/api/v1/example', 'PUT');
    $middleware = new FormatApiErrorResponse;
    $response = $middleware->handle($request, fn () => response()->json([
        'message' => 'Токен проверен, но Telegram не завершил настройку.',
    ], 502));

    expect(json_decode((string) $response->getContent(), true))->toBe([
        'message' => 'Токен проверен, но Telegram не завершил настройку. Код ошибки: API-UPSTREAM-502.',
        'error_code' => 'API-UPSTREAM-502',
    ]);
});

it('assigns captcha-specific codes while keeping the challenge payload', function () {
    $request = Request::create('/api/v1/example', 'POST');
    $middleware = new FormatApiErrorResponse;
    $response = $middleware->handle($request, fn () => response()->json([
        'message' => 'Для продолжения подтвердите, что вы не робот.',
        'error' => 'captcha_required',
        'captcha' => ['site_key' => 'public-site-key'],
    ], 428));

    expect(json_decode((string) $response->getContent(), true))->toBe([
        'message' => 'Для продолжения подтвердите, что вы не робот. Код ошибки: API-CAPTCHA-001.',
        'error_code' => 'API-CAPTCHA-001',
        'error' => 'captcha_required',
        'captcha' => ['site_key' => 'public-site-key'],
    ]);

    foreach ([
        ['captcha_invalid', 422, 'API-CAPTCHA-002'],
        ['captcha_unavailable', 503, 'API-CAPTCHA-003'],
    ] as [$sourceCode, $status, $expectedCode]) {
        $response = $middleware->handle(
            Request::create('/api/v1/example', 'POST'),
            fn () => response()->json(['error' => $sourceCode], $status),
        );

        expect(json_decode((string) $response->getContent(), true)['error_code'])
            ->toBe($expectedCode);
    }
});

it('does not rewrite non-API errors', function () {
    $request = Request::create('/web/example', 'GET');
    $middleware = new FormatApiErrorResponse;
    $response = $middleware->handle(
        $request,
        fn () => response()->json(['message' => 'Original response'], 404),
    );

    expect(json_decode((string) $response->getContent(), true))->toBe([
        'message' => 'Original response',
    ]);
});

it('preserves response headers when formatting an API error', function () {
    $request = Request::create('/api/v1/example', 'GET');
    $middleware = new FormatApiErrorResponse;
    $response = $middleware->handle(
        $request,
        fn () => response()->json(['message' => 'Method not allowed'], 405)
            ->header('Allow', 'POST'),
    );

    expect($response->headers->get('Allow'))->toBe('POST');
});

it('hides internal server exception details from API responses', function () {
    $request = Request::create('/api/v1/example', 'GET');
    $middleware = new FormatApiErrorResponse;
    $response = $middleware->handle($request, fn () => response()->json([
        'message' => 'SQLSTATE[secret]: internal database detail',
        'exception' => 'Illuminate\\Database\\QueryException',
        'trace' => ['sensitive'],
    ], 500));

    expect(json_decode((string) $response->getContent(), true))->toBe([
        'message' => 'Произошла внутренняя ошибка сервера. Код ошибки: API-SERVER-500.',
        'error_code' => 'API-SERVER-500',
    ]);
});

it('preserves a controlled localized server error without exposing debug fields', function () {
    $request = Request::create('/api/v1/example', 'POST');
    $middleware = new FormatApiErrorResponse;
    $response = $middleware->handle($request, fn () => response()->json([
        'message' => 'Сервис временно недоступен. Попробуйте позже.',
    ], 503));

    expect(json_decode((string) $response->getContent(), true))->toBe([
        'message' => 'Сервис временно недоступен. Попробуйте позже. Код ошибки: API-SERVICE-503.',
        'error_code' => 'API-SERVICE-503',
    ]);
});
