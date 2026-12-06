<?php

namespace Smartlife\Locations\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;

/**
 * @extends Factory<District>
 */
class DistrictFactory extends Factory
{
    protected $model = District::class;

    public function definition(): array
    {
        return [
            'governorate_id' => Governorate::factory(),
            'name_ar' => 'حي '.fake()->unique()->numberBetween(1, 99999),
            'name_en' => fake()->streetName(),
            'sort' => 0,
            'is_visible' => true,
        ];
    }

    public function hidden(): static
    {
        return $this->state(['is_visible' => false]);
    }
}
