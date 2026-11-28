<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Payments\PaymentGateway;
use App\Models\Booking;
use App\Observers\BookingObserver;
use App\Payments\DemoPaymentGateway;
use App\Payments\YooKassaPaymentGateway;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Booking::observe(BookingObserver::class);
    }

    public function register(): void
    {
        $this->app->bind(PaymentGateway::class, function (): PaymentGateway {
            return match (config('payments.driver')) {
                'demo' => $this->app->make(DemoPaymentGateway::class),
                'yookassa' => $this->app->make(YooKassaPaymentGateway::class),
                default => throw new \InvalidArgumentException('Unsupported payment gateway driver.'),
            };
        });
    }
}
