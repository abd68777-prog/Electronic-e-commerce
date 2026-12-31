<?php

namespace App\Jobs;

use App\Services\Monitoring\Heartbeats;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sent to the queue every minute: when a worker runs it, the queue is alive (MON1). Unique while it
 * waits, so a stopped worker does not come back to a pile of them.
 */
class QueueHeartbeat implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Shorter than the stale limit, so one that got lost is replaced before the queue looks stopped. */
    public int $uniqueFor = 180;

    public function handle(Heartbeats $heartbeats): void
    {
        $heartbeats->beatQueue($this->queue ?? Heartbeats::defaultQueue());
    }
}
