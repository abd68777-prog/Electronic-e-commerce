<?php

namespace App\Services\Monitoring;

use App\Enums\EmailStatus;
use App\Models\EmailLog;
use App\Services\ExchangeRateService;
use Closure;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Spatie\Backup\BackupDestination\BackupDestination;
use Throwable;

/**
 * The numbers behind the developers' dashboard (MON1, GET /health/metrics). Counts, times and sizes
 * only: no customer data, no prices and no error texts. A group that cannot be read is null, and why
 * is in the log, so one stopped service never hides the others.
 */
class SystemMetrics
{
    public function __construct(
        private readonly Heartbeats $heartbeats,
        private readonly ScheduleLog $schedule,
        private readonly ExchangeRateService $exchangeRate,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return [
            'environment' => SystemHealth::environment(),
            'server_time' => now()->toIso8601ZuluString(),
            'app' => [
                'release' => config('smartlife.monitor.release') ?: null,
                'php' => PHP_VERSION,
                'laravel' => Application::VERSION,
            ],
            'database' => $this->group('database', $this->database(...)),
            'queue' => $this->group('queue', $this->queue(...)),
            'scheduler' => $this->group('scheduler', $this->scheduler(...)),
            'server' => $this->group('server', $this->server(...)),
            'backup' => $this->group('backup', $this->backup(...)),
            'external' => $this->group('external', $this->external(...)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function database(): array
    {
        DB::connection()->getPdo();
        $start = hrtime(true);
        DB::select('select 1');
        $latency = round((hrtime(true) - $start) / 1e6, 2);

        $status = collect(DB::select("show global status where Variable_name in ('Threads_connected', 'Slow_queries', 'Uptime')"))
            ->pluck('Value', 'Variable_name');
        $size = DB::selectOne('select sum(data_length + index_length) as bytes from information_schema.tables where table_schema = database()');

        return [
            'latency_ms' => $latency,
            'connections' => (int) $status['Threads_connected'],
            'max_connections' => (int) DB::selectOne('select @@max_connections as value')->value,
            'slow_queries' => (int) $status['Slow_queries'],
            'uptime_seconds' => (int) $status['Uptime'],
            'size_mb' => round((int) $size->bytes / 1024 ** 2, 1),
            'pending_migrations' => $this->pendingMigrations(),
        ];
    }

    private function pendingMigrations(): int
    {
        /** @var Migrator $migrator */
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]);

        return count(array_diff(array_keys($files), $migrator->getRepository()->getRan()));
    }

    /**
     * @return array<string, mixed>
     */
    private function queue(): array
    {
        $queue = Heartbeats::defaultQueue();
        $connection = Queue::connection();
        $oldest = $connection->creationTimeOfOldestPendingJob($queue);
        $heartbeat = $this->heartbeats->queue($queue);

        $failed = DB::connection(config('queue.failed.database'))->table(config('queue.failed.table'))
            ->where('failed_at', '>=', now()->subDay())
            ->selectRaw("json_unquote(json_extract(payload, '$.displayName')) as job, count(*) as total")
            ->groupBy('job')->orderByDesc('total')->orderBy('job')->get()
            ->map(fn (object $row): array => ['job' => class_basename((string) $row->job), 'count' => (int) $row->total]);

        return [
            'name' => $queue,
            'pending' => $connection->pendingSize($queue),
            'delayed' => $connection->delayedSize($queue),
            'reserved' => $connection->reservedSize($queue),
            'oldest_pending_seconds' => $oldest === null ? null : max(0, now()->getTimestamp() - (int) $oldest),
            'failed_24h' => $failed->sum('count'),
            'failed_24h_by_job' => $failed->all(),
            'last_heartbeat_at' => $heartbeat?->toIso8601ZuluString(),
            'is_stale' => Heartbeats::isStale($heartbeat),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function scheduler(): array
    {
        $heartbeat = $this->heartbeats->scheduler();

        return [
            'last_heartbeat_at' => $heartbeat?->toIso8601ZuluString(),
            'is_stale' => Heartbeats::isStale($heartbeat),
            'tasks' => $this->schedule->tasks(),
        ];
    }

    /**
     * The host's own numbers, which a container reads from /proc. Null where there is no /proc (Windows).
     *
     * @return array<string, mixed>
     */
    private function server(): array
    {
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        $uptime = $this->proc('uptime');

        preg_match_all('/^processor\s*:/m', $this->proc('cpuinfo'), $cores);
        preg_match_all('/^(MemTotal|MemAvailable):\s+(\d+) kB$/m', $this->proc('meminfo'), $lines);
        $memory = array_combine($lines[1], array_map(intval(...), $lines[2]));

        return [
            'load' => $load === false ? null : array_combine(['1m', '5m', '15m'], array_map(fn (float $value): float => round($value, 2), $load)),
            'cpu_cores' => count($cores[0]) ?: null,
            'memory' => ! isset($memory['MemTotal'], $memory['MemAvailable']) ? null : [
                'used_percent' => round(($memory['MemTotal'] - $memory['MemAvailable']) / $memory['MemTotal'] * 100, 1),
                'available_mb' => intdiv($memory['MemAvailable'], 1024),
                'total_mb' => intdiv($memory['MemTotal'], 1024),
            ],
            'disk' => SystemHealth::disk(),
            'uptime_seconds' => $uptime === '' ? null : (int) $uptime,
        ];
    }

    private function proc(string $file): string
    {
        return is_readable("/proc/{$file}") ? (string) file_get_contents("/proc/{$file}") : '';
    }

    /**
     * The newest backup on each backup disk.
     *
     * @return list<array<string, mixed>>
     */
    private function backup(): array
    {
        return array_map(function (string $disk): array {
            $destination = BackupDestination::create($disk, (string) config('backup.backup.name'));
            $newest = $destination->newestBackup();

            return [
                'disk' => $disk,
                'is_reachable' => $destination->isReachable(),
                'last_backup_at' => $newest?->date()->utc()->toIso8601ZuluString(),
                'size_mb' => $newest === null ? null : round($newest->sizeInBytes() / 1024 ** 2, 2),
            ];
        }, array_values((array) config('backup.backup.destination.disks')));
    }

    /**
     * @return array<string, mixed>
     */
    private function external(): array
    {
        return [
            'sp_today' => $this->exchangeRate->readings(),
            'emails' => [
                'failed_24h' => EmailLog::query()->where('status', EmailStatus::Failed)->where('updated_at', '>=', now()->subDay())->count(),
            ],
        ];
    }

    /**
     * @param  Closure(): array<array-key, mixed>  $read
     * @return array<array-key, mixed>|null
     */
    private function group(string $name, Closure $read): ?array
    {
        try {
            return $read();
        } catch (Throwable $exception) {
            rescue(fn () => Log::error("Metrics not read: {$name}", ['reason' => $exception->getMessage()]), report: false);

            return null;
        }
    }
}
