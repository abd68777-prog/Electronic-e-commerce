<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

/**
 * Tells the storefront (Next.js) which cached pages to refresh: POST {STORE_REVALIDATE_URL} with
 * {"tags": [...]} and the shared secret in X-Revalidate-Secret (x-revalidate in the contract).
 * Anything but 2xx fails and is retried.
 */
class RevalidateStorefront implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 30;

    /**
     * @param  list<string>  $tags
     */
    public function __construct(public readonly array $tags) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 30, 60, 120];
    }

    public function handle(): void
    {
        $url = config('smartlife.revalidate.url');

        if (blank($url)) {
            return;
        }

        Http::timeout(10)
            ->acceptJson()
            ->withHeaders(['X-Revalidate-Secret' => (string) config('smartlife.revalidate.secret')])
            ->post($url, ['tags' => $this->tags])
            ->throw();
    }
}
