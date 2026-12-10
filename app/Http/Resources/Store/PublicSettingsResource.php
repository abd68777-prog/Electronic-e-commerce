<?php

namespace App\Http\Resources\Store;

use App\Enums\PaymentMethod;
use App\Http\Resources\Concerns\LocalizedName;
use App\Services\ExchangeRateService;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * PublicSettings. Wraps the array of ContentService::publicSettings().
 */
class PublicSettingsResource extends JsonResource
{
    use LocalizedName;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $store = $this->resource['store'];
        $map = (array) ($store['map'] ?? []);
        $rate = app(ExchangeRateService::class)->current();
        $social = array_filter((array) ($store['social'] ?? []), fn (mixed $url) => is_string($url) && $url !== '');

        return [
            'store' => [
                'name' => $this->localized($store['name_ar'] ?? null, $store['name_en'] ?? null) ?? config('app.name'),
                'logo' => ImageUrls::fromUpload($store['logo_path'] ?? null),
                'whatsapp' => self::text($store['whatsapp'] ?? null),
                'phone' => self::text($store['phone'] ?? null),
                'address' => self::text($this->localized($store['address_ar'] ?? null, $store['address_en'] ?? null)),
                'email' => self::text($store['email'] ?? null),
                'map' => isset($map['lat'], $map['lng']) ? ['lat' => (float) $map['lat'], 'lng' => (float) $map['lng']] : null,
                'social' => (object) $social,
            ],
            'payment_methods' => array_map(fn (PaymentMethod $method) => $method->value, $this->resource['payment_methods']),
            'currency' => [
                'exchange_rate' => $rate['rate'],
                'updated_at' => $rate['updated_at'],
                'syp_step' => (int) config('smartlife.exchange_rate.syp_step'),
            ],
        ];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
