<?php

namespace App\Services\Monitoring;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Proof that the scheduler and the queue worker are running (MON1): each writes its time to the
 * cache every minute (routes/console.php). A heartbeat older than config
 * smartlife.monitor.stale_seconds, or none at all, means the process stopped.
 */
class Heartbeats
{
    private const SCHEDULER_KEY = 'scheduler:heartbeat';

    private const QUEUE_KEY = 'queue:heartbeat:';

    public function beatScheduler(): void
    {
        Cache::forever(self::SCHEDULER_KEY, now()->getTimestamp());
    }

    public function beatQueue(string $queue): void
    {
        Cache::forever(self::QUEUE_KEY.$queue, now()->getTimestamp());
    }

    public function scheduler(): ?Carbon
    {
        return $this->read(self::SCHEDULER_KEY);
    }

    public function queue(?string $queue = null): ?Carbon
    {
        return $this->read(self::QUEUE_KEY.($queue ?? self::defaultQueue()));
    }

    public static function isStale(?Carbon $heartbeat): bool
    {
        return $heartbeat === null || self::age($heartbeat) > (int) config('smartlife.monitor.stale_seconds');
    }

    /**
     * Seconds since a heartbeat.
     */
    public static function age(Carbon $heartbeat): int
    {
        return max(0, now()->getTimestamp() - $heartbeat->getTimestamp());
    }

    public static function defaultQueue(): string
    {
        return (string) config('queue.connections.'.config('queue.default').'.queue', 'default');
    }

    private function read(string $key): ?Carbon
    {
        $timestamp = Cache::get($key);

        return $timestamp === null ? null : Carbon::createFromTimestampUTC((int) $timestamp);
    }
}
