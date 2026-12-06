<?php

namespace Database\Factories;

use App\Models\Brand;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Brand>
 */
class BrandFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name_ar' => 'ماركة '.fake()->unique()->numberBetween(1, 999999),
            'name_en' => $nameEn = fake()->unique()->company(),
            'slug' => Str::slug($nameEn).'-'.fake()->unique()->numberBetween(1, 999999),
            'sort' => 0,
            'is_visible' => true,
        ];
    }
}
