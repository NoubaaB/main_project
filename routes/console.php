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
Schedule::command('ai:prune-voice-temp')->hourly();
Schedule::command('ai:prune-mutation-exports')->hourly();
Schedule::command('ai:prune-expired-exports')->daily();

Schedule::command('ai:proactive-monitor')
    ->everyThirtyMinutes()
    ->when(fn () => config('ai_proactive.enabled') && !(app()->environment('production') && !config('ai_proactive.allow_in_production')));

Schedule::command('ai:proactive-daily-report')
    ->dailyAt((string) config('ai_proactive.daily_report_time', '07:30'))
    ->when(fn () => config('ai_proactive.enabled') && config('ai_proactive.daily_report_enabled') && !(app()->environment('production') && !config('ai_proactive.allow_in_production')));

Schedule::command('charges:check-reminders')
    ->everyFifteenMinutes()
    ->withoutOverlapping();
