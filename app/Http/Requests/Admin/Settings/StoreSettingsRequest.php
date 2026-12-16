<?php

namespace App\Http\Requests\Admin\Settings;

use App\Rules\UploadedPath;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * StoreSettings (the whole group). whatsapp is the international number in digits, without +.
 */
class StoreSettingsRequest extends FormRequest
{
    /** A link copied from Google Maps, long or short. */
    private const GOOGLE_MAPS = '~^https://((www\.)?google\.[a-z]{2,3}(\.[a-z]{2})?/maps|maps\.google\.[a-z]{2,3}(\.[a-z]{2})?(/|\?)|maps\.app\.goo\.gl/|goo\.gl/maps/)~i';

    public const SOCIAL = ['facebook', 'instagram', 'telegram', 'tiktok', 'youtube'];

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name_ar' => ['required', 'string', 'max:120'],
            'name_en' => ['nullable', 'string', 'max:120'],
            'logo_path' => ['nullable', 'string', new UploadedPath('store_logo')],
            'whatsapp' => ['nullable', 'string', 'regex:/^\d{8,15}$/'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address_ar' => ['nullable', 'string', 'max:255'],
            'address_en' => ['nullable', 'string', 'max:255'],
            'hours_ar' => ['nullable', 'string', 'max:255'],
            'hours_en' => ['nullable', 'string', 'max:255'],
            'map_url' => ['nullable', 'string', 'max:500', 'url:https', 'regex:'.self::GOOGLE_MAPS],
            'map' => ['nullable', 'array:lat,lng'],
            'map.lat' => ['nullable', 'required_with:map.lng', 'numeric', 'between:-90,90'],
            'map.lng' => ['nullable', 'required_with:map.lat', 'numeric', 'between:-180,180'],
            'email' => ['nullable', 'string', 'email', 'max:190'],
            'social' => ['nullable', 'array:'.implode(',', self::SOCIAL)],
            'social.*' => ['nullable', 'string', 'max:255', 'url:https'],
        ];
    }
}
