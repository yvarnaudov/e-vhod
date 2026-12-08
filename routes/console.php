<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Monthly fees become per-unit charges; safe to run daily because generation is idempotent.
Schedule::command('charges:generate')->dailyAt('02:00')->onOneServer();

Schedule::command('announcements:send-due')->hourly()->onOneServer();
Schedule::command('surveys:send-due')->hourly()->onOneServer();
Schedule::command('charges:remind')->dailyAt('09:00')->onOneServer();
Schedule::command('audit:prune')->dailyAt('03:30')->onOneServer();
Schedule::command('contracts:remind')->dailyAt('08:00')->onOneServer();
Schedule::command('duties:remind')->dailyAt('08:15')->onOneServer();
Schedule::command('notifications:prune')->dailyAt('03:45')->onOneServer();
