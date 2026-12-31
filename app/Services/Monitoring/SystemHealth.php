<?php

namespace App\Services\Monitoring;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * What GET /health answers (MON1): whether the database, the cache, the queue worker and the
 * scheduler work. For the developers' monitoring only: the owner is never told from here, and why a
 * check failed goes to the log, never into the response.
 */
class SystemHealth
{
    public const OK = 'ok';

    public const FAILED = 'failed';

    /**
     * Not known, because what it depends on is the one that failed: the heartbeats are in the cache,
     * and the scheduler sends the queue its heartbeat.
     */
    public const UNKNOWN = 'unknown';

    private const PROBE_KEY = 'health:probe';

    public function __construct(private readonly Heartbeats $heartbeats) {}

    /**
     * @return array{status: string, environment: ?string, server_time: string, checks: array<string, array<string, mixed>>}
     *
     * @throws ApiException 503 SERVICE_UNAVAILABLE when a check failed, with every check in details
     */
    public function report(): array
    {
        $checks = [
            'database' => $this->timed('database', fn () => DB::select('select 1')),
            'cache' => $this->timed('cache', $this->probeCache(...)),
        ];

        $scheduler = $this->heartbeat('scheduler', $checks['cache'], fn () => $this->heartbeats->scheduler());
        $checks['queue'] = $this->heartbeat('queue', $scheduler, fn () => $this->heartbeats->queue());
        $checks['scheduler'] = $scheduler;

        $failed = array_keys(array_filter($checks, fn (array $check): bool => $check['status'] === self::FAILED));
        $checks['disk'] = self::disk();

        if ($failed !== []) {
            throw new ApiException(
                'SERVICE_UNAVAILABLE',
                503,
                ['checks' => $checks],
                __('health.down', ['services' => implode(__('health.separator'), array_map(fn (string $name): string => __("health.services.{$name}"), $failed))]),
                ['Cache-Control' => 'no-store'],
            );
        }

        return [
            'status' => self::OK,
            'environment' => self::environment(),
            'server_time' => now()->toIso8601ZuluString(),
            'checks' => $checks,
        ];
    }

    /**
     * production or staging. APP_ENV is "production" on both, so it is set on its own (MONITOR_ENV).
     */
    public static function environment(): ?string
    {
        return config('smartlife.monitor.environment') ?: null;
    }

    /**
     * The disk the app writes to. Numbers only: a full disk shows in the other checks.
     *
     * @return array{used_percent: float, free_gb: float, total_gb: float}|null
     */
    public static function disk(): ?array
    {
        $total = @disk_total_space(storage_path());
        $free = @disk_free_space(storage_path());

        return ! $total || $free === false ? null : [
            'used_percent' => round(($total - $free) / $total * 100, 1),
            'free_gb' => round($free / 1024 ** 3, 1),
            'total_gb' => round($total / 1024 ** 3, 1),
        ];
    }

    private function probeCache(): void
    {
        Cache::put(self::PROBE_KEY, self::OK, 10);

        if (Cache::get(self::PROBE_KEY) !== self::OK) {
            throw new RuntimeException('The cache did not return the value just written.');
        }
    }

    /**
     * @return array{status: string, latency_ms: ?float}
     */
    private function timed(string $name, Closure $check): array
    {
        $start = hrtime(true);

        try {
            $check();
        } catch (Throwable $exception) {
            $this->logFailure($name, $exception->getMessage());

            return ['status' => self::FAILED, 'latency_ms' => null];
        }

        return ['status' => self::OK, 'latency_ms' => round((hrtime(true) - $start) / 1e6, 2)];
    }

    /**
     * @param  array{status: string}  $dependsOn  The check this one cannot be judged without
     * @param  Closure(): ?Carbon  $read
     * @return array{status: string, last_heartbeat_at: ?string, age_seconds: ?int}
     */
    private function heartbeat(string $name, array $dependsOn, Closure $read): array
    {
        if ($dependsOn['status'] === self::UNKNOWN) {
            return ['status' => self::UNKNOWN, 'last_heartbeat_at' => null, 'age_seconds' => null];
        }

        try {
            $last = $read();
        } catch (Throwable $exception) {
            // The cache's own check has already logged why.
            if ($dependsOn['status'] === self::OK) {
                $this->logFailure($name, $exception->getMessage());
            }

            return ['status' => self::UNKNOWN, 'last_heartbeat_at' => null, 'age_seconds' => null];
        }

        $status = match (true) {
            ! Heartbeats::isStale($last) => self::OK,
            $dependsOn['status'] === self::FAILED => self::UNKNOWN,
            default => self::FAILED,
        };

        if ($status === self::FAILED) {
            $this->logFailure($name, $last === null ? 'No heartbeat yet.' : 'Last heartbeat '.Heartbeats::age($last).' seconds ago.');
        }

        return [
            'status' => $status,
            'last_heartbeat_at' => $last?->toIso8601ZuluString(),
            'age_seconds' => $last === null ? null : Heartbeats::age($last),
        ];
    }

    /**
     * A log that cannot be written (a full disk) must not hide which service failed.
     */
    private function logFailure(string $name, string $reason): void
    {
        rescue(fn () => Log::error("Health check failed: {$name}", ['reason' => $reason]), report: false);
    }
}
