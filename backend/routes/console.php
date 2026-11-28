<?php

use App\Jobs\ReconcileYooKassaPayments;
use App\Jobs\ReleaseEligiblePayments;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new ReleaseEligiblePayments)->everyMinute();
Schedule::job(new ReconcileYooKassaPayments)->dailyAt('04:00');
