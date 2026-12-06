<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductImage>
 */
class ProductImageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'option_value_id' => null,
            'path_base' => 'products/'.fake()->uuid(),
            'width' => 1600,
            'height' => 1600,
            'sort' => 0,
        ];
    }
}
