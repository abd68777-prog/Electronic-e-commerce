<?php

namespace Smartlife\Locations\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Smartlife\Locations\Models\Country;

/**
 * @extends Factory<Country>
 */
class CountryFactory extends Factory
{
    protected $model = Country::class;

    public function definition(): array
    {
        return [
            'code' => fake()->unique()->lexify('??'),
            'name_ar' => 'دولة '.fake()->unique()->numberBetween(1, 99999),
            'name_en' => fake()->country(),
            'phone_code' => '+'.fake()->numberBetween(1, 999),
        ];
    }
}
