<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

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
            'logo_url' => filled($logo) ? Storage::disk('public')->url($logo) : null,
            'whatsapp' => $store['whatsapp'] ?? null,
            'phone' => $store['phone'] ?? null,
            'address_ar' => $store['address_ar'] ?? null,
            'address_en' => $store['address_en'] ?? null,
            'map' => isset($map['lat'], $map['lng']) ? ['lat' => (float) $map['lat'], 'lng' => (float) $map['lng']] : null,
            'email' => $store['email'] ?? null,
            'social' => (object) array_filter((array) ($store['social'] ?? []), fn (mixed $url) => is_string($url) && $url !== ''),
        ];
    }
}
