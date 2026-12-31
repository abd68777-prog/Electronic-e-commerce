<?php

namespace App\Services\Monitoring;

use App\Support\PersonalData;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\Logs\Log;

/**
 * The last step before anything goes to Sentry (config/sentry.php): customers' data is masked in the
 * texts that can carry it. Bodies, query strings, headers, users and query values are never collected
 * at all (data_collection).
 */
class SentryScrubber
{
    /**
     * An error or a transaction.
     */
    public static function event(Event $event): Event
    {
        if ($event->getMessage() !== null) {
            $event->setMessage(
                PersonalData::mask($event->getMessage()),
                PersonalData::maskAll($event->getMessageParams()),
                $event->getMessageFormatted() === null ? null : PersonalData::mask($event->getMessageFormatted()),
            );
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(PersonalData::mask($exception->getValue()));
        }

        foreach ($event->getSpans() as $span) {
            $span->setDescription($span->getDescription() === null ? null : PersonalData::mask($span->getDescription()));
            $span->setData(PersonalData::maskAll($span->getData()));
        }

        return $event->setExtra(PersonalData::maskAll($event->getExtra()));
    }

    public static function breadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        foreach (PersonalData::maskAll($breadcrumb->getMetadata()) as $name => $value) {
            $breadcrumb = $breadcrumb->withMetadata((string) $name, $value);
        }

        return $breadcrumb->getMessage() === null
            ? $breadcrumb
            : $breadcrumb->withMessage(PersonalData::mask($breadcrumb->getMessage()));
    }

    public static function log(Log $log): Log
    {
        $log->setBody(PersonalData::mask($log->getBody()));

        foreach (PersonalData::maskAll($log->attributes()->toSimpleArray()) as $name => $value) {
            $log->setAttribute($name, $value);
        }

        return $log;
    }
}
