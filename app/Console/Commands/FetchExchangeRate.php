<?php

namespace App\Console\Commands;

use App\Exceptions\ExchangeRateRejected;
use App\Exceptions\ExchangeRateUnavailable;
use App\Services\ExchangeRateService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Reads the USD rate from SP Today (scheduled three times a day). With a manual rate it reads
 * nothing, to spare the monthly requests of the plan. A failure keeps the rate in use
 * and is logged; after stale_hours without a good reading the owner is notified.
 */
#[Signature('exchange-rate:fetch')]
#[Description('Read the USD rate in Syrian pounds from SP Today')]
class FetchExchangeRate extends Command
{
    public function handle(ExchangeRateService $rates): int
    {
        if ($rates->settings()['mode'] === 'manual') {
            $this->info('The store uses a manual rate: SP Today is not read.');

            return self::SUCCESS;
        }

        try {
            $this->info($rates->fetch() ? 'The rate changed: '.$rates->rate() : 'The rate did not change.');
        } catch (ExchangeRateUnavailable|ExchangeRateRejected $exception) {
            Log::warning('exchange-rate:fetch failed', ['message' => $exception->getMessage()]);
            $this->warn($exception->getMessage());
        }

        $rates->checkStale();

        return self::SUCCESS;
    }
}
