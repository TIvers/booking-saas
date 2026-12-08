<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TelegramBotApi
{
    public function call(string $token, string $method, array $payload = []): Response
    {
        $apiBase = rtrim((string) config('services.telegram.api_base'), '/');
        if ($apiBase === '') {
            throw new RuntimeException('Не задан адрес Telegram Bot API.');
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout(10)
                ->post("{$apiBase}/bot{$token}/{$method}", $payload);
        } catch (ConnectionException) {
            throw new TelegramBotUpstreamException(
                "Не удалось связаться с Telegram при вызове метода «{$method}».",
            );
        }

        if (! $response->successful()) {
            $message = "Метод Telegram API «{$method}» вернул HTTP {$response->status()}.";
            if ($response->serverError()) {
                throw new TelegramBotUpstreamException($message);
            }

            throw new RuntimeException(
                $message,
            );
        }

        if (! $response->json('ok')) {
            throw new RuntimeException(
                "Telegram отклонил запрос при выполнении метода «{$method}».",
            );
        }

        return $response;
    }
}
