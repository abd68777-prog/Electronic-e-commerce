<?php

namespace App\Services\Monitoring;

use App\Support\PersonalData;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Tells the developers that a queued job failed for good (MON2), once in ten minutes for each kind of
 * job, so an outage that fails a hundred of them is one message.
 */
class FailedJobAlerts
{
    public const EVERY_MINUTES = 10;

    private const THROTTLE_KEY = 'alerts:job-failed:';

    public function __construct(private readonly TelegramAlerts $telegram) {}

    public function report(JobFailed $event): void
    {
        $job = $event->job->resolveName();
        $key = self::THROTTLE_KEY.$job;

        if (! Cache::add($key, true, now()->addMinutes(self::EVERY_MINUTES))) {
            return;
        }

        // Masked before it is cut: half a phone number would not be recognised.
        $sent = $this->telegram->send('job_failed', [
            'job' => class_basename($job),
            'queue' => $event->job->getQueue(),
            'reason' => class_basename($event->exception).': '.Str::limit(PersonalData::mask($event->exception->getMessage()), 500),
            'minutes' => self::EVERY_MINUTES,
        ]);

        // Nobody was told, so the next failure tries again.
        if (! $sent) {
            Cache::forget($key);
        }
    }
}
