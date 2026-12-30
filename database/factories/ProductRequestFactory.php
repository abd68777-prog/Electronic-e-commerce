<?php

namespace Database\Factories;

use App\Enums\ProductRequestStatus;
use App\Models\ProductRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductRequest>
 */
class ProductRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->customer(),
            'description' => fake()->sentence(),
            'image_path' => null,
            'status' => ProductRequestStatus::New,
        ];
    }
}
