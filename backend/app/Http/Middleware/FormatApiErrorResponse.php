<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class FormatApiErrorResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $status = $response->getStatusCode();

        if (
            $status < 400
            || ! $request->is('api') && ! $request->is('api/*')
        ) {
            return $response;
        }

        $payload = json_decode((string) $response->getContent(), true);
        $payload = \is_array($payload) ? $payload : [];

        $catalog = config('api_errors.codes', []);
        $sourceCode = $payload['error'] ?? null;
        $definition = \is_string($sourceCode)
            ? collect($catalog)->first(
                static fn (array $entry): bool => \in_array($sourceCode, $entry['source_codes'] ?? [], true),
            )
            : null;
        $definition ??= collect($catalog)->first(
            static fn (array $entry): bool => \in_array($status, $entry['http_statuses'], true)
                && ! isset($entry['source_codes']),
        );
        $code = $definition['code'] ?? ($status >= 500 ? 'API-HTTP-5XX' : 'API-HTTP-4XX');
        $defaultMessage = match ($code) {
            'API-VAL-001' => 'Проверьте правильность заполнения полей.',
            'API-CAPTCHA-001' => 'Для продолжения подтвердите, что вы не робот.',
            'API-CAPTCHA-002' => 'Проверка не пройдена. Повторите попытку.',
            'API-CAPTCHA-003' => 'Проверка временно недоступна. Попробуйте позже.',
            'API-AUTH-001' => 'Для продолжения необходимо войти в аккаунт.',
            'API-AUTH-002' => 'У вас недостаточно прав для выполнения этого действия.',
            'API-RES-404' => 'Запрошенная страница или запись не найдена.',
            'API-METHOD-405' => 'Это действие не поддерживается.',
            'API-CONFLICT-409' => 'Действие невозможно из-за текущего состояния данных.',
            'API-BOOKING-001' => 'Выбранное время уже недоступно. Выберите другой свободный слот.',
            'API-SESSION-419' => 'Сеанс истёк. Обновите страницу и повторите действие.',
            'API-RATE-429' => 'Слишком много запросов. Подождите и повторите попытку.',
            'API-REQUEST-400' => 'Не удалось обработать запрос. Проверьте введённые данные.',
            'API-UPSTREAM-502' => 'Не удалось получить ответ от внешнего сервиса.',
            'API-SERVICE-503' => 'Сервис временно недоступен. Повторите попытку позже.',
            'API-SERVER-500' => 'Произошла внутренняя ошибка сервера.',
            'API-HTTP-5XX' => 'Произошла ошибка сервера. Повторите попытку позже.',
            default => 'Не удалось выполнить запрос. Проверьте данные и повторите попытку.',
        };

        $message = $defaultMessage;

        $hasDebugDetails = array_intersect(['exception', 'file', 'line', 'trace'], array_keys($payload)) !== [];
        if (
            ! $hasDebugDetails
            && \is_string($payload['message'] ?? null)
            && preg_match('/\p{Cyrillic}/u', $payload['message']) === 1
        ) {
            $message = $payload['message'];
        }

        $body = [
            'message' => $this->withCode($message, $code),
            'error_code' => $code,
        ];

        if (\is_array($payload['errors'] ?? null)) {
            foreach ($payload['errors'] as $field => $messages) {
                if (! \is_array($messages)) {
                    continue;
                }

                $body['errors'][$field] = array_map(function (mixed $fieldMessage) use ($code): string {
                    $localized = \is_string($fieldMessage)
                        && preg_match('/\p{Cyrillic}/u', $fieldMessage) === 1
                        ? $fieldMessage
                        : 'Проверьте значение этого поля.';

                    return $this->withCode($localized, $code);
                }, $messages);
            }
        }

        if ($status < 500) {
            foreach (['error', 'captcha'] as $safeKey) {
                if (\array_key_exists($safeKey, $payload)) {
                    $body[$safeKey] = $payload[$safeKey];
                }
            }
        }

        $formatted = response()->json($body, $status);
        $bodyHeaders = ['content-type', 'content-length', 'content-encoding', 'transfer-encoding'];
        foreach ($response->headers->all() as $header => $values) {
            if (! \in_array(strtolower($header), $bodyHeaders, true)) {
                $formatted->headers->set($header, $values);
            }
        }
        foreach ($response->headers->getCookies() as $cookie) {
            $formatted->headers->setCookie($cookie);
        }

        return $formatted;
    }

    private function withCode(string $message, string $code): string
    {
        $suffix = "Код ошибки: {$code}.";

        return str_contains($message, $code) ? $message : rtrim($message)." {$suffix}";
    }
}
