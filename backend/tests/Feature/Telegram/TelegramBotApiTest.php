<?php

declare(strict_types=1);

use App\Services\Telegram\TelegramBotApi;
use App\Services\Telegram\TelegramBotUpstreamException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

it('sends Bot API calls through the configured base URL', function () {
    config()->set('services.telegram.api_base', 'https://tg.iversdev.online');

    Http::fake([
        'tg.iversdev.online/*' => Http::response([
            'ok' => true,
            'result' => ['id' => 123456789],
        ]),
    ]);

    $response = app(TelegramBotApi::class)->call('123456789:test-token', 'getMe');

    expect($response->json('result.id'))->toBe(123456789);
    Http::assertSent(
        fn (ClientRequest $request): bool => $request->url()
            === 'https://tg.iversdev.online/bot123456789:test-token/getMe'
    );
});

it('reports Telegram API rejections in Russian', function () {
    config()->set('services.telegram.api_base', 'https://tg-proxy.test');
    Http::fake([
        'tg-proxy.test/*' => Http::response(['ok' => false, 'description' => 'Unauthorized'], 401),
    ]);

    expect(fn () => app(TelegramBotApi::class)->call('123456789:private-token', 'getMe'))
        ->toThrow(RuntimeException::class, 'Метод Telegram API «getMe» вернул HTTP 401.');
});

it('treats a Telegram connection failure as an upstream error', function () {
    config()->set('services.telegram.api_base', 'https://tg-proxy.test');
    Http::fake([
        'tg-proxy.test/*' => Http::failedConnection('network unavailable'),
    ]);

    expect(fn () => app(TelegramBotApi::class)->call('123456789:test-token', 'getMe'))
        ->toThrow(
            TelegramBotUpstreamException::class,
            'Не удалось связаться с Telegram при вызове метода «getMe».',
        );
});
