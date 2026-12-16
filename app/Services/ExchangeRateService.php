<?php

namespace App\Services;

use App\Auth\Abilities;
use App\Enums\AuditType;
use App\Exceptions\ExchangeRateUnavailable;
use App\Models\AdminNotification;
use App\Models\ExchangeRate;
use App\Models\Order;
use App\Models\Setting;
use App\Services\Storefront\RevalidateBuffer;
use App\Support\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The USD rate in new Syrian pounds (FX1). Prices stay in USD; every pound amount is converted
 * from its USD amount at the current rate and rounded up to config smartlife.exchange_rate.syp_step.
 *
 * The rate is the SP Today USD sell rate in Damascus (read every 30 minutes, plus an optional
 * margin), or a manual rate the owner sets. A change revalidates the storefront tag
 * exchange-rate. Scoped: the current rate is read once per request or job.
 */
class ExchangeRateService
{
    public const CACHE_KEY = 'exchange_rate.current';

    public const REVALIDATE_TAG = 'exchange-rate';

    /** SP Today reports old pounds (before two zeros were dropped) as unit "old". */
    private const OLD_POUNDS_PER_NEW = '100';

    /** @var array{rate: ?string, source: ?string, updated_at: ?string}|null */
    private ?array $current = null;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly RevalidateBuffer $revalidate,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * The rate the store uses now: new SYP per USD (null until one is known), where it comes from
     * (sp_today or manual) and when it took this value (ISO 8601 UTC).
     *
     * @return array{rate: ?string, source: ?string, updated_at: ?string}
     */
    public function current(): array
    {
        return $this->current ??= Cache::rememberForever(self::CACHE_KEY, fn (): array => $this->compute());
    }

    public function rate(): ?string
    {
        return $this->current()['rate'];
    }

    /**
     * A USD amount in new pounds at the current rate (null without an amount or a rate).
     */
    public function toSyp(?string $usd): ?string
    {
        return $this->toSypAt($usd, $this->rate());
    }

    /**
     * A USD amount in new pounds at a given rate (an order's), rounded up to the pound step.
     */
    public function toSypAt(?string $usd, ?string $rate): ?string
    {
        if ($usd === null || $rate === null) {
            return null;
        }

        return Money::toSyp($usd, $rate, (int) config('smartlife.exchange_rate.syp_step'));
    }

    /**
     * Adds {key}_syp next to each of these keys present in a price view, at the current rate.
     *
     * @param  array<string, mixed>  $view
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public function withSyp(array $view, array $keys): array
    {
        return $this->withSypAt($view, $keys, $this->rate());
    }

    /**
     * withSyp() at a given rate.
     *
     * @param  array<string, mixed>  $view
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public function withSypAt(array $view, array $keys, ?string $rate): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $view)) {
                $view[$key.'_syp'] = $this->toSypAt($view[$key], $rate);
            }
        }

        return $view;
    }

    /**
     * Totals in pounds. The subtotal, the goods (subtotal less discount) and the delivery fee are
     * converted, and the rest follows, so subtotal_syp - discount_total_syp + delivery_fee_syp =
     * total_syp always. Every total_syp of a quote or an order comes from here.
     *
     * @param  string  $goods  The total without the delivery fee
     * @return array{subtotal_syp: ?string, discount_total_syp: ?string, delivery_fee_syp: ?string, total_syp: ?string}
     */
    public function totalsAt(string $subtotal, string $goods, ?string $deliveryFee, ?string $rate): array
    {
        $subtotalSyp = $this->toSypAt($subtotal, $rate);
        $goodsSyp = $this->toSypAt($goods, $rate);
        $feeSyp = $this->toSypAt($deliveryFee, $rate);

        return [
            'subtotal_syp' => $subtotalSyp,
            'discount_total_syp' => $subtotalSyp === null ? null : bcsub($subtotalSyp, $goodsSyp, 0),
            'delivery_fee_syp' => $feeSyp,
            'total_syp' => $goodsSyp === null ? null : bcadd($goodsSyp, $feeSyp ?? '0', 0),
        ];
    }

    /**
     * totalsAt() of an order, at its own rate.
     *
     * @return array{subtotal_syp: ?string, discount_total_syp: ?string, delivery_fee_syp: ?string, total_syp: ?string}
     */
    public function orderTotals(Order $order): array
    {
        return $this->totalsAt($order->subtotal, $order->goodsTotal(), $order->delivery_fee, $order->exchange_rate);
    }

    /**
     * The owner's choice: SP Today (auto, with an optional margin) or a manual rate.
     *
     * @return array{mode: string, manual_rate: ?string, margin_pct: string}
     */
    public function settings(): array
    {
        $stored = (array) $this->settings->get(SettingsService::EXCHANGE_RATE, []);

        return [
            'mode' => ($stored['mode'] ?? 'auto') === 'manual' ? 'manual' : 'auto',
            'manual_rate' => isset($stored['manual_rate']) ? Money::format((string) $stored['manual_rate']) : null,
            'margin_pct' => Money::format((string) ($stored['margin_pct'] ?? '0')),
        ];
    }

    /**
     * Everything the panel shows: the settings, the rate in use, and the last SP Today reading.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $latest = $this->latest();

        return [
            ...$this->settings(),
            ...$this->current(),
            'sp_today' => $latest === null ? null : [
                'rate' => $latest->rate,
                'provider_updated_at' => $latest->provider_updated_at?->toIso8601ZuluString(),
                'checked_at' => $latest->checked_at->toIso8601ZuluString(),
            ],
            'is_stale' => $this->isStale(),
        ];
    }

    /**
     * Saves the owner's settings (audited) and applies the rate they give.
     *
     * @param  array{mode: string, manual_rate?: ?string, margin_pct?: ?string}  $data
     * @return array<string, mixed>
     */
    public function update(array $data): array
    {
        $value = [
            'mode' => $data['mode'],
            'manual_rate' => $data['mode'] === 'manual' ? Money::format((string) $data['manual_rate']) : null,
            'margin_pct' => Money::format((string) ($data['margin_pct'] ?? '0')),
        ];

        $rateBefore = $this->current()['rate'];

        DB::transaction(function () use ($value, $rateBefore): void {
            [$before, $after] = $this->audit->diff($this->settings(), $value);
            $this->settings->set(SettingsService::EXCHANGE_RATE, $value);

            if ($after !== []) {
                $this->audit->log(AuditType::Settings, 'settings.exchange_rate_updated', 'setting', $before, $after);
            }

            $this->refresh($rateBefore);
        });

        return $this->state();
    }

    /**
     * Reads SP Today. A rate equal to the last one only updates checked_at; a new one is saved and
     * applied. A change above max_change_pct is refused (and the owner notified) unless $force,
     * which the owner's manual refresh uses.
     *
     * @return bool Whether the rate changed
     *
     * @throws ExchangeRateUnavailable
     */
    public function fetch(bool $force = false): bool
    {
        [$rate, $providerUpdatedAt] = $this->read();
        $latest = $this->latest();

        if ($latest !== null && bccomp($latest->rate, $rate, 2) === 0) {
            $latest->update(['checked_at' => now(), 'provider_updated_at' => $providerUpdatedAt ?? $latest->provider_updated_at]);

            return false;
        }

        if (! $force && $latest !== null && $this->changePct($latest->rate, $rate) > (int) config('smartlife.exchange_rate.max_change_pct')) {
            $this->notifyOnce('exchange_rate.rejected', $latest->id, ['rate' => $rate, 'previous_rate' => $latest->rate], 6);

            throw new ExchangeRateUnavailable("The SP Today rate {$rate} is too far from {$latest->rate}.");
        }

        $rateBefore = $this->current()['rate'];

        DB::transaction(function () use ($rate, $providerUpdatedAt, $latest, $force, $rateBefore): void {
            $row = ExchangeRate::query()->create(['rate' => $rate, 'provider_updated_at' => $providerUpdatedAt, 'checked_at' => now()]);

            if ($force) {
                $this->audit->log(AuditType::Settings, 'settings.exchange_rate_refreshed', 'exchange_rate', ['rate' => $latest?->rate], ['rate' => $row->rate], $row->id);
            }

            $this->refresh($rateBefore);
        });

        return true;
    }

    /**
     * SP Today not read successfully for stale_hours while the store uses it: the owner is
     * notified (at most once in that time).
     */
    public function checkStale(): bool
    {
        if (! $this->isStale()) {
            return false;
        }

        $this->notifyOnce('exchange_rate.stale', $this->latest()->id ?? 0, ['rate' => $this->rate()], (int) config('smartlife.exchange_rate.stale_hours'));

        return true;
    }

    /**
     * The panel accounts that see exchange_rate.* notifications.
     */
    public static function notificationAbility(): string
    {
        return Abilities::SETTINGS_MANAGE;
    }

    /**
     * @return array{0: string, 1: ?Carbon}
     *
     * @throws ExchangeRateUnavailable
     */
    private function read(): array
    {
        $key = config('smartlife.exchange_rate.key');

        if (blank($key)) {
            throw new ExchangeRateUnavailable('SPTODAY_API_KEY is not set.');
        }

        try {
            $response = Http::timeout(15)->acceptJson()->withHeaders(['X-API-Key' => $key])
                ->get(config('smartlife.exchange_rate.url'))->throw();
        } catch (ConnectionException|RequestException $exception) {
            throw new ExchangeRateUnavailable('SP Today could not be read: '.$exception->getMessage(), previous: $exception);
        }

        $data = $response->json('data');
        $usd = collect(is_array($data['currencies'] ?? null) ? $data['currencies'] : [])
            ->first(fn (mixed $currency) => is_array($currency) && ($currency['code'] ?? null) === 'USD');
        $sell = data_get($usd, 'cities.'.config('smartlife.exchange_rate.city').'.sell');

        if ($response->json('ok') !== true || ! is_numeric($sell)) {
            throw new ExchangeRateUnavailable('SP Today returned no USD sell rate.');
        }

        $rate = match ($data['unit'] ?? null) {
            'new' => Money::format((string) $sell),
            'old' => Money::format(bcdiv((string) $sell, self::OLD_POUNDS_PER_NEW, 10)),
            default => throw new ExchangeRateUnavailable('SP Today returned an unknown unit.'),
        };

        if (bccomp($rate, '1', 2) < 0 || bccomp($rate, '100000', 2) > 0) {
            throw new ExchangeRateUnavailable("SP Today returned an unlikely rate {$rate}.");
        }

        try {
            $updatedAt = Carbon::parse((string) ($usd['updated_at'] ?? $data['updated_at'] ?? ''))->utc();
        } catch (Throwable) {
            $updatedAt = null;
        }

        return [$rate, ($usd['updated_at'] ?? $data['updated_at'] ?? null) === null ? null : $updatedAt];
    }

    /**
     * The rate from the settings and the last SP Today reading.
     *
     * @return array{rate: ?string, source: ?string, updated_at: ?string}
     */
    private function compute(): array
    {
        $settings = $this->settings();

        if ($settings['mode'] === 'manual' && $settings['manual_rate'] !== null) {
            return [
                'rate' => $settings['manual_rate'],
                'source' => 'manual',
                'updated_at' => Setting::query()->find(SettingsService::EXCHANGE_RATE)?->updated_at?->toIso8601ZuluString(),
            ];
        }

        $latest = $this->latest();

        if ($latest === null) {
            return ['rate' => null, 'source' => null, 'updated_at' => null];
        }

        $factor = bcadd('1', bcdiv($settings['margin_pct'], '100', 10), 10);

        return [
            'rate' => Money::format(bcmul($latest->rate, $factor, 10)),
            'source' => 'sp_today',
            'updated_at' => $latest->created_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * Recomputes the rate in use; when it differs from $before (read before the change was
     * saved), the storefront revalidates its prices.
     */
    private function refresh(?string $before): void
    {
        $this->current = $this->compute();
        Cache::forever(self::CACHE_KEY, $this->current);

        if ($this->current['rate'] !== $before) {
            $this->revalidate->add(self::REVALIDATE_TAG);
        }
    }

    private function isStale(): bool
    {
        if ($this->settings()['mode'] === 'manual') {
            return false;
        }

        $checkedAt = $this->latest()?->checked_at;

        return $checkedAt === null || $checkedAt->lt(now()->subHours((int) config('smartlife.exchange_rate.stale_hours')));
    }

    private function latest(): ?ExchangeRate
    {
        return ExchangeRate::query()->latest('id')->first();
    }

    private function changePct(string $from, string $to): float
    {
        return abs((float) bcdiv(bcmul(bcsub($to, $from, 10), '100', 10), $from, 4));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function notifyOnce(string $type, int $subjectId, array $data, int $withinHours): void
    {
        $recent = AdminNotification::query()->where('type', $type)->where('created_at', '>=', now()->subHours($withinHours))->exists();

        if (! $recent) {
            $this->notifications->notify($type, 'exchange_rate', $subjectId, $data);
        }
    }
}
