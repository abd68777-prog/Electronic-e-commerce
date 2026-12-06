<?php

namespace Smartlife\Locations\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Smartlife\Locations\Models\Country;
use Smartlife\Locations\Models\Governorate;

/**
 * @extends Factory<Governorate>
 */
class GovernorateFactory extends Factory
{
    protected $model = Governorate::class;

    public function definition(): array
    {
        return [
            'country_id' => Country::factory(),
            'name_ar' => 'محافظة '.fake()->unique()->numberBetween(1, 99999),
            'name_en' => fake()->city(),
            'sort' => 0,
            'delivery_enabled' => true,
            'center_lat' => fake()->latitude(32, 37),
            'center_lng' => fake()->longitude(35, 42),
        ];
    }

    public function deliveryDisabled(): static
    {
        return $this->state(['delivery_enabled' => false]);
    }
}
