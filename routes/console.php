<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Pull iGaming API rounds into player wallets (also happens on webhook / page loads).
Artisan::command('igaming:sync', function () {
    $n = app(\App\Services\IGamingRounds::class)->sync(true);
    $this->info("Applied {$n} new round(s).");
})->purpose('Apply new iGaming API game rounds to player wallets');

\Illuminate\Support\Facades\Schedule::command('igaming:sync')->everyMinute()->withoutOverlapping();
