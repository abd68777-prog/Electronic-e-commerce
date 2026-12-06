<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Variant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'category_id' => Category::factory(),
            'brand_id' => null,
            'name_ar' => $nameAr = 'منتج '.fake()->unique()->numberBetween(1, 999999),
            'name_en' => $nameEn = fake()->unique()->words(3, true),
            'slug' => Str::slug($nameEn).'-'.fake()->unique()->numberBetween(1, 999999),
            'model_number' => strtoupper(fake()->bothify('??-####')),
            'is_featured' => false,
            'featured_sort' => 0,
            'is_visible' => false,
            'wholesale_excluded' => false,
            'search_text' => mb_strtolower($nameAr.' '.$nameEn),
            'is_available' => false,
            'is_publishable' => false,
        ];
    }

    /**
     * A visible, publishable product with a priced default variant and an image, as
     * ProductDisplayService (T10) would leave it.
     */
    public function published(): static
    {
        return $this->state(fn (): array => [
            'is_visible' => true,
            'is_available' => true,
            'is_publishable' => true,
            'published_at' => now(),
        ])->afterCreating(function (Product $product): void {
            $variant = Variant::factory()->for($product)->create();
            ProductImage::factory()->for($product)->create();

            $product->forceFill([
                'display_variant_id' => $variant->id,
                'display_retail_price' => $variant->retail_price,
                'display_compare_at_price' => $variant->compare_at_price,
                'display_wholesale_price' => $variant->wholesale_price,
            ])->save();
        });
    }
}
