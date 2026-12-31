<?php

namespace App\Services\Monitoring;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Tells the developers that no worker runs the queue, every hour while it lasts, and that one is back
 * (MON2). The limit is the one of GET /health: config smartlife.monitor.stale_seconds.
 *
 * The scheduler runs this check and also sends the queue its heartbeat. So after a pause of the
 * scheduler (a deploy, a restart) the heartbeat is old while the worker is fine, and the worker is
 * given the whole limit again before it is called stopped.
 */
class QueueWorkerAlerts
{
    private const STATE_KEY = 'alerts:queue-worker';

    private const REPEAT_SECONDS = 3600;

    /** The check runs every minute; a longer gap means the scheduler was not running. */
    private const PAUSE_SECONDS = 150;

    public function __construct(
        private readonly Heartbeats $heartbeats,
        private readonly TelegramAlerts $telegram,
    ) {}

    /**
     * @return bool Whether a worker runs the queue, as far as this check knows
     */
    public function check(): bool
    {
        $now = now()->getTimestamp();
        /** @var array{checked_at: int, watching_since: int, down_since: ?int, alerted_at: ?int}|null $state */
        $state = Cache::get(self::STATE_KEY);

        if ($state === null || $now - $state['checked_at'] > self::PAUSE_SECONDS) {
            $state = ['watching_since' => $now, 'down_since' => $state['down_since'] ?? null, 'alerted_at' => $state['alerted_at'] ?? null];
        }

        $heartbeat = $this->heartbeats->queue();
        $isStale = Heartbeats::isStale($heartbeat);
        $isDown = $isStale && $now - $state['watching_since'] >= (int) config('smartlife.monitor.stale_seconds');

        if ($isDown && ($state['alerted_at'] === null || $now - $state['alerted_at'] >= self::REPEAT_SECONDS)) {
            $downSince = $heartbeat?->getTimestamp() ?? $state['watching_since'];

            if ($this->alert('queue_down', $downSince)) {
                $state = [...$state, 'down_since' => $downSince, 'alerted_at' => $now];
            }
        } elseif (! $isStale && $state['alerted_at'] !== null && $this->alert('queue_back', $state['down_since'] ?? $state['alerted_at'])) {
            $state = [...$state, 'down_since' => null, 'alerted_at' => null];
        }

        Cache::forever(self::STATE_KEY, [...$state, 'checked_at' => $now]);

        return ! $isDown;
    }

    private function alert(string $key, int $downSince): bool
    {
        return $this->telegram->send($key, [
            'queue' => Heartbeats::defaultQueue(),
            'minutes' => intdiv(Heartbeats::age(Carbon::createFromTimestampUTC($downSince)), 60),
        ]);
    }
}
