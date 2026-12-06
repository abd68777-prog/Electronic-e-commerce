<?php

namespace Database\Factories;

use App\Models\OptionType;
use App\Models\OptionValue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OptionValue>
 */
class OptionValueFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'option_type_id' => OptionType::factory(),
            'name_ar' => 'قيمة '.fake()->unique()->numberBetween(1, 999999),
            'name_en' => fake()->word(),
            'color_hex' => null,
            'sort' => 0,
            'is_hidden' => false,
        ];
    }
}
