<?php

namespace Database\Factories;

use App\Models\Testimonial;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Testimonial>
 */
class TestimonialFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->firstName(),
            'city' => null,
            'text' => fake()->sentence(),
            'image_path' => null,
            'product_id' => null,
            'is_active' => true,
            'sort' => 0,
        ];
    }
}
