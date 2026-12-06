<?php

namespace Database\Factories;

use App\Models\Address;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Smartlife\Locations\Models\Governorate;

/**
 * @extends Factory<Address>
 */
class AddressFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'label' => 'المنزل',
            'governorate_id' => Governorate::factory(),
            'district_id' => null,
            'district_other' => fake()->streetName(),
            'address_line' => fake()->streetAddress(),
            'lat' => fake()->latitude(32, 37),
            'lng' => fake()->longitude(35, 42),
            'is_default' => false,
        ];
    }
}
