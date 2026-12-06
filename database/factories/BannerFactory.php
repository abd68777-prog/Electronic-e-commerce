<?php

namespace Database\Factories;

use App\Enums\BannerLinkType;
use App\Models\Banner;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Banner>
 */
class BannerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'image_desktop_ar' => 'banners/'.fake()->uuid(),
            'image_mobile_ar' => 'banners/'.fake()->uuid(),
            'link_type' => BannerLinkType::None,
            'link_target' => null,
            'sort' => 0,
            'is_active' => true,
        ];
    }
}
