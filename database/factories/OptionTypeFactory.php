<?php

namespace Database\Factories;

use App\Enums\OptionDisplay;
use App\Models\OptionType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OptionType>
 */
class OptionTypeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name_ar' => 'خيار '.fake()->unique()->numberBetween(1, 999999),
            'name_en' => fake()->word(),
            'display' => OptionDisplay::Button,
            'has_images' => false,
            'sort' => 0,
        ];
    }

    /**
     * A colour: drawn as swatches, and the product's pictures change with it.
     */
    public function swatch(): static
    {
        return $this->state(['display' => OptionDisplay::Swatch, 'has_images' => true]);
    }
}
