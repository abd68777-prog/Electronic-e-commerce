<?php

namespace Database\Factories;

use App\Models\Category;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Category>
 */
class CategoryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'parent_id' => null,
            'name_ar' => 'تصنيف '.fake()->unique()->numberBetween(1, 999999),
            'name_en' => $nameEn = fake()->unique()->words(2, true),
            'slug' => Str::slug($nameEn),
            'sort' => 0,
            'is_visible' => true,
        ];
    }
}
