<?php

namespace App\Services\Monitoring;

use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;

/**
 * The last run of every scheduled command, for the developers' metrics (MON1). The schedule is only
 * known to the console, so the scheduler also saves its list of commands, for the API to read.
 */
class ScheduleLog
{
    private const TASKS_KEY = 'scheduler:tasks';

    private const RUN_KEY = 'scheduler:run:';

    /**
     * Saves which commands are scheduled and when.
     */
    public function saveTasks(Schedule $schedule): void
    {
        Cache::forever(self::TASKS_KEY, array_map(fn (Event $event): array => [
            'command' => self::name($event),
            'expression' => $event->expression,
            'timezone' => (string) ($event->timezone ?: config('app.timezone')),
        ], $schedule->events()));
    }

    /**
     * Saves how a run ended. A command that exits with an error is reported finished, then failed.
     */
    public function record(ScheduledTaskFinished|ScheduledTaskFailed $event): void
    {
        Cache::forever(self::RUN_KEY.self::name($event->task), [
            'finished_at' => now()->toIso8601ZuluString(),
            'duration_ms' => (int) round($event->runtime * 1000),
            'ok' => $event instanceof ScheduledTaskFinished && (int) $event->task->exitCode === 0,
        ]);
    }

    /**
     * @return list<array{command: string, expression: string, timezone: string, last_run: array{finished_at: string, duration_ms: int, ok: bool}|null}>
     */
    public function tasks(): array
    {
        return array_map(fn (array $task): array => [
            ...$task,
            'last_run' => Cache::get(self::RUN_KEY.$task['command']),
        ], Cache::get(self::TASKS_KEY, []));
    }

    /**
     * The artisan command with its options, or the name of a scheduled job or closure.
     */
    private static function name(Event $event): string
    {
        return $event->command === null
            ? class_basename($event->getSummaryForDisplay())
            : trim(str($event->command)->after('artisan')->replace(["'", '"'], '')->value());
    }
}
