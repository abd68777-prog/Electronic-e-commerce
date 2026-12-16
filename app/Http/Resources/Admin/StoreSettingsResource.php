<?php

namespace App\Http\Resources\Admin;

use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * StoreSettings from the store.info setting. logo_url is read-only.
 *
 * @property array<string, mixed> $resource
 */
class StoreSettingsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $store = $this->resource;
        $map = (array) ($store['map'] ?? []);
        $logo = $store['logo_path'] ?? null;

        return [
            'name_ar' => (string) ($store['name_ar'] ?? ''),
            'name_en' => $store['name_en'] ?? null,
            'logo_path' => $logo,
            'logo_url' => ImageUrls::file($logo),
            'whatsapp' => $store['whatsapp'] ?? null,
            'phone' => $store['phone'] ?? null,
            'address_ar' => $store['address_ar'] ?? null,
            'address_en' => $store['address_en'] ?? null,
            'hours_ar' => $store['hours_ar'] ?? null,
            'hours_en' => $store['hours_en'] ?? null,
            'map_url' => $store['map_url'] ?? null,
            'map' => isset($map['lat'], $map['lng']) ? ['lat' => (float) $map['lat'], 'lng' => (float) $map['lng']] : null,
            'email' => $store['email'] ?? null,
            'social' => (object) array_filter((array) ($store['social'] ?? []), fn (mixed $url) => is_string($url) && $url !== ''),
        ];
    }
}
