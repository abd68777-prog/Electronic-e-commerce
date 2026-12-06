<?php

namespace Database\Factories;

use App\Enums\CouponScope;
use App\Models\Coupon;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Coupon>
 */
class CouponFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->bothify('SAVE####'),
            'pct' => '10.00',
            'uses_count' => 0,
            'once_per_customer' => true,
            'scope' => CouponScope::All,
            'is_active' => true,
        ];
    }
}
