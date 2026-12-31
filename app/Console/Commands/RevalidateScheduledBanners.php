<?php

namespace App\Console\Commands;

use App\Models\Banner;
use App\Services\AnnouncementService;
use App\Services\Storefront\RevalidateBuffer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Runs every minute: when an active banner started or ended since the last run, the store's cached
 * home page is refreshed, so the banner shows or hides on time (REQ13). The announcement bar does the
 * same for the public settings (REQ20).
 */
#[Signature('banners:revalidate')]
#[Description('Refresh the store home page when a scheduled banner starts or ends, and its settings for the announcement bar')]
class RevalidateScheduledBanners extends Command
{
    public const LAST_RUN_KEY = 'banners.revalidated_until';

    public function handle(RevalidateBuffer $revalidate, AnnouncementService $announcement): int
    {
        $now = now();
        $since = Carbon::parse(Cache::get(self::LAST_RUN_KEY, $now->copy()->subMinutes(10)->toIso8601String()));

        $changed = Banner::query()->where('is_active', true)
            ->where(fn ($dates) => $dates
                ->where(fn ($start) => $start->where('starts_at', '>', $since)->where('starts_at', '<=', $now))
                ->orWhere(fn ($end) => $end->where('ends_at', '>', $since)->where('ends_at', '<=', $now)))
            ->exists();

        if ($changed) {
            $revalidate->add('home');
            $this->info('A banner started or ended.');
        }

        if ($announcement->switchedBetween($since, $now)) {
            $revalidate->add('settings');
            $this->info('The announcement bar started or ended.');
        }

        Cache::forever(self::LAST_RUN_KEY, $now->toIso8601String());

        return self::SUCCESS;
    }
}
