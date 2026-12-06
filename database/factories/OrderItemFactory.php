<?php

namespace Database\Factories;

use App\Enums\PriceType;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'variant_id' => null,
            'product_id' => null,
            'product_name_ar' => 'منتج '.fake()->numberBetween(1, 999999),
            'product_name_en' => fake()->words(3, true),
            'price_type' => PriceType::Retail,
            'unit_price' => '50.00',
            'qty' => 2,
            'line_total' => '100.00',
            'coupon_eligible' => true,
        ];
    }
}
