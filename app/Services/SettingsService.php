<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Models\Setting;
use App\Services\Storefront\RevalidateBuffer;
use Illuminate\Support\Facades\Cache;

/**
 * Store settings kept in the `settings` table (unique key, JSON value). Every read goes through
 * the cache under settings:{key}; set() writes the row and forgets that cache entry.
 *
 * Keys in use (seeded by ProductionSeeder):
 *  - store.info: name_ar/en, logo_path, whatsapp, phone, address_ar/en, map {lat, lng}, email, social;
 *  - payments.methods: {cod: bool, shamcash: bool};
 *  - payments.shamcash: {account_number, account_name, qr_path, instructions_ar, instructions_en}.
 */
class SettingsService
{
    public const STORE = 'store.info';

    public const PAYMENT_METHODS = 'payments.methods';

    public const SHAMCASH = 'payments.shamcash';

    /** The announcement bar (AnnouncementService). */
    public const ANNOUNCEMENT = 'content.announcement';

    /** {mode: auto|manual, manual_rate, margin_pct} (ExchangeRateService). */
    public const EXCHANGE_RATE = 'currency.exchange_rate';

    /**
     * Settings already read in this request or job (the service is scoped: see AppServiceProvider).
     *
     * @var array<string, array{value?: mixed}>
     */
    private array $read = [];

    public function get(string $key, mixed $default = null): mixed
    {
        // Wrapped in an array so a missing key is cached too (the cache never stores null).
        $stored = $this->read[$key] ??= Cache::rememberForever(self::cacheKey($key), function () use ($key): array {
            $setting = Setting::query()->find($key);

            return $setting === null ? [] : ['value' => $setting->value];
        });

        return array_key_exists('value', $stored) ? $stored['value'] : $default;
    }

    public function set(string $key, mixed $value): void
    {
        Setting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget(self::cacheKey($key));
        unset($this->read[$key]);

        app(RevalidateBuffer::class)->add('settings');
    }

    /**
     * Every setting whose key starts with "{$prefix}.", keyed by the full key.
     *
     * @return array<string, mixed>
     */
    public function group(string $prefix): array
    {
        $keys = Setting::query()->where('key', 'like', addcslashes($prefix, '%_\\').'.%')->orderBy('key')->pluck('key');

        return $keys->mapWithKeys(fn (string $key) => [$key => $this->get($key)])->all();
    }

    /**
     * The payment methods turned on, in the order of PaymentMethod.
     *
     * @return list<PaymentMethod>
     */
    public function enabledPaymentMethods(): array
    {
        $methods = (array) $this->get(self::PAYMENT_METHODS, []);

        return array_values(array_filter(PaymentMethod::cases(), fn (PaymentMethod $method) => ($methods[$method->value] ?? false) === true));
    }

    private static function cacheKey(string $key): string
    {
        return "settings:{$key}";
    }
}
