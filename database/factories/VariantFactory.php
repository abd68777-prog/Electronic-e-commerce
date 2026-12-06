<?php

namespace Database\Factories;

use App\Enums\VariantStatus;
use App\Models\Product;
use App\Models\Variant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Variant>
 */
class VariantFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'combination_key' => 'default',
            'retail_price' => '100.00',
            'wholesale_price' => '90.00',
            'compare_at_price' => null,
            'is_available' => true,
            'sort' => 0,
            'status' => VariantStatus::Active,
        ];
    }
}
