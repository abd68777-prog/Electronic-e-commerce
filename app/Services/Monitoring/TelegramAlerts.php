<?php

namespace App\Services\Monitoring;

use App\Support\PersonalData;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends the developers an alert through their Telegram bot (MON2). It is sent at once, not queued: a
 * stopped queue is one of the things it reports. It never throws, so an alert never breaks what it is
 * about. Without a bot token or a chat, nothing is sent.
 */
class TelegramAlerts
{
    /** Telegram refuses a message of more than 4096 characters. */
    private const MAX_LENGTH = 3500;

    /**
     * Sends one text of lang/ar/alerts.php under a first line that names the server. Customers' data
     * in it is masked.
     *
     * @param  array<string, string|int>  $replace
     * @return bool Whether Telegram took it
     */
    public function send(string $key, array $replace = []): bool
    {
        $token = (string) config('smartlife.monitor.telegram.token');
        $chat = (string) config('smartlife.monitor.telegram.chat_id');

        if ($token === '' || $chat === '') {
            return false;
        }

        try {
            $text = $this->header()."\n".PersonalData::mask(__("alerts.{$key}", $replace, 'ar'));

            $response = Http::timeout(5)->connectTimeout(5)->asJson()->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chat,
                'text' => mb_substr($text, 0, self::MAX_LENGTH),
                'link_preview_options' => ['is_disabled' => true],
            ]);

            if ($response->successful()) {
                return true;
            }

            $this->logFailure('HTTP '.$response->status());
        } catch (Throwable $exception) {
            // Its message holds the address asked for, and the address holds the token.
            $this->logFailure($exception::class);
        }

        return false;
    }

    /**
     * Which server is speaking, first in every message.
     */
    private function header(): string
    {
        $environment = SystemHealth::environment();
        $server = match ($environment) {
            'production' => '🔴 PRODUCTION',
            'staging' => '🧪 STAGING',
            null => '❓ '.__('alerts.unknown_environment', [], 'ar'),
            default => '❓ '.mb_strtoupper($environment),
        };

        return "{$server} | Smart Life API";
    }

    private function logFailure(string $reason): void
    {
        rescue(fn () => Log::error('Telegram alert not sent', ['reason' => $reason]), report: false);
    }
}
