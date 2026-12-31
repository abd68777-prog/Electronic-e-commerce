<?php

namespace App\Console\Commands;

use App\Services\Monitoring\QueueWorkerAlerts;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Alerts the developers when no worker runs the queue, and when one is back (scheduled every minute).
 */
#[Signature('app:check-queue-workers')]
#[Description('Alert the developers when the queue has no worker')]
class CheckQueueWorkers extends Command
{
    public function handle(QueueWorkerAlerts $alerts): int
    {
        $this->info($alerts->check() ? 'The queue has a worker.' : 'The queue has no worker.');

        return self::SUCCESS;
    }
}
