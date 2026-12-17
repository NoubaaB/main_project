<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('invoices:check-due-settlements')->dailyAt('08:00');
Schedule::command('ai:evaluate-triggers')->everyMinute();
Schedule::command('ai:prune-attachments')->hourly();
Schedule::command('ai:prune-mutation-exports')->hourly();
