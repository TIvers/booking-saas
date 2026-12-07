<?php

declare(strict_types=1);

use App\Services\Auth\AdaptiveCaptchaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

function adaptiveCaptchaRequest(string $ip, ?string $token = null): Request
{
    return Request::create(
        '/api/v1/auth/login',
        'POST',
        $token === null ? [] : ['captcha_token' => $token],
        server: ['REMOTE_ADDR' => $ip],
    );
}

function recordAdaptiveCaptchaFailures(AdaptiveCaptchaService $captcha, Request $request, int $count): void
{
    for ($attempt = 0; $attempt < $count; $attempt++) {
        $captcha->recordFailure($request, 'login');
    }
}

it('requests Turnstile only after three recorded authentication failures', function () {
    config([
        'services.turnstile.site_key' => 'test-site-key',
        'services.turnstile.secret_key' => 'test-secret-key',
    ]);
    $ip = '192.0.2.43';
    $request = adaptiveCaptchaRequest($ip);
    $captcha = app(AdaptiveCaptchaService::class);
    RateLimiter::clear('adaptive-captcha:login:'.hash('sha256', $ip));

    expect($captcha->requireIfNeeded($request, 'login'))->toBeNull();

    recordAdaptiveCaptchaFailures($captcha, $request, 3);

    $response = $captcha->requireIfNeeded($request, 'login');

    expect($response?->getStatusCode())->toBe(428)
        ->and($response?->getData(true)['error'])->toBe('captcha_required')
        ->and($response?->getData(true)['captcha']['site_key'])->toBe('test-site-key');
});

it('verifies a Turnstile token with Cloudflare and clears the failure counter', function () {
    config([
        'services.turnstile.site_key' => 'test-site-key',
        'services.turnstile.secret_key' => 'test-secret-key',
    ]);
    $ip = '192.0.2.44';
    $request = adaptiveCaptchaRequest($ip);
    $captcha = app(AdaptiveCaptchaService::class);
    $key = 'adaptive-captcha:login:'.hash('sha256', $ip);
    RateLimiter::clear($key);
    recordAdaptiveCaptchaFailures($captcha, $request, 3);
    Http::fake([
        'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => true]),
    ]);

    $response = $captcha->requireIfNeeded(adaptiveCaptchaRequest($ip, 'valid-token'), 'login');

    expect($response)->toBeNull()
        ->and(RateLimiter::attempts($key))->toBe(0);
    Http::assertSent(fn ($request): bool => $request['secret'] === 'test-secret-key'
        && $request['response'] === 'valid-token'
        && $request['remoteip'] === $ip);
});

it('rejects invalid Turnstile tokens and fails closed when verification is unavailable', function () {
    config([
        'services.turnstile.site_key' => 'test-site-key',
        'services.turnstile.secret_key' => 'test-secret-key',
    ]);
    $ip = '192.0.2.45';
    $request = adaptiveCaptchaRequest($ip);
    $captcha = app(AdaptiveCaptchaService::class);
    recordAdaptiveCaptchaFailures($captcha, $request, 3);
    Http::fakeSequence('https://challenges.cloudflare.com/turnstile/v0/siteverify')
        ->push(['success' => false])
        ->push([], 503);

    $invalid = $captcha->requireIfNeeded(adaptiveCaptchaRequest($ip, 'invalid-token'), 'login');

    expect($invalid?->getStatusCode())->toBe(422)
        ->and($invalid?->getData(true)['error'])->toBe('captcha_invalid');

    $unavailable = $captcha->requireIfNeeded(adaptiveCaptchaRequest($ip, 'another-token'), 'login');

    expect($unavailable?->getStatusCode())->toBe(503)
        ->and($unavailable?->getData(true)['error'])->toBe('captcha_unavailable');
});
