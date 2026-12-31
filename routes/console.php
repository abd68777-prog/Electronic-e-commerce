<?php

use App\Jobs\QueueHeartbeat;
use App\Services\Monitoring\Heartbeats;
use App\Services\Monitoring\ScheduleLog;
use Illuminate\Console\Scheduling\Schedule as ScheduleRegistry;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Times are Damascus time (the store's), run by `schedule:work` (compose) or cron `schedule:run`.

// Heartbeats (MON1): GET /health answers 503 when the scheduler or the queue worker stops writing its own.
Schedule::call(function (Heartbeats $heartbeats, ScheduleLog $log, ScheduleRegistry $schedule): void {
    $heartbeats->beatScheduler();
    $log->saveTasks($schedule);
})->name('scheduler:heartbeat')->everyMinute();
Schedule::job(new QueueHeartbeat)->everyMinute();
// The developers' alert when the queue has no worker, and when one is back (MON2).
Schedule::command('app:check-queue-workers')->everyMinute();

// Backups (config/backup.php): the database and storage/app, then backups older than 14 days go.
Schedule::command('backup:run')->dailyAt('03:00')->timezone('Asia/Damascus')->withoutOverlapping()->onOneServer();
Schedule::command('backup:clean')->dailyAt('03:30')->timezone('Asia/Damascus')->withoutOverlapping()->onOneServer();

// The USD rate in Syrian pounds from SP Today (FX1). Its free plan answers 100 requests a month: three
// a day are 93 at most, and the rest is for the owner's "read now".
Schedule::command('exchange-rate:fetch')->cron('0 10,14,18 * * *')->timezone('Asia/Damascus')->withoutOverlapping()->onOneServer();

// Banners and the announcement bar that started or ended: the store's pages are refreshed.
Schedule::command('banners:revalidate')->everyMinute()->withoutOverlapping()->onOneServer();

// Panel notifications older than 90 days (AdminNotification::prunable).
Schedule::command('model:prune')->dailyAt('04:00')->timezone('Asia/Damascus')->onOneServer();

// Failed queue jobs are kept a week.
Schedule::command('queue:prune-failed --hours=168')->weekly()->timezone('Asia/Damascus')->onOneServer();

// Expired API tokens (config sanctum.expiration), kept a day after they expire.
Schedule::command('sanctum:prune-expired --hours=24')->daily()->timezone('Asia/Damascus')->onOneServer();
