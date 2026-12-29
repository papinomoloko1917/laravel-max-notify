<?php

use App\Services\DahuaDiscovery\ConnectionDraft;
use App\Services\ProcessPulse;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('camera-events:prune')
    ->dailyAt('03:00')
    ->withoutOverlapping();

Schedule::command('camera-events:reconcile')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('max:recover-deliveries')->everyMinute()->withoutOverlapping(5);

Schedule::call(fn () => ProcessPulse::beat('scheduler'))->name('monitor:scheduler')->everyMinute();

Schedule::call(fn () => ConnectionDraft::prune())
    ->name('dahua:expire-drafts')->everyFiveMinutes()->withoutOverlapping(5);
