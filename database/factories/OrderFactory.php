<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Smartlife\Locations\Models\Governorate;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'type' => OrderType::Retail,
            'status' => OrderStatus::PendingConfirmation,
            'payment_method' => PaymentMethod::Cod,
            'customer_name' => fake()->name(),
            'customer_phone' => '+9639'.fake()->numerify('########'),
            'customer_email' => fake()->unique()->safeEmail(),
            'governorate_id' => Governorate::factory(),
            'governorate_name' => 'دمشق',
            'district_name' => 'المزة',
            'district_other' => false,
            'address_line' => fake()->streetAddress(),
            'lat' => fake()->latitude(32, 37),
            'lng' => fake()->longitude(35, 42),
            'subtotal' => '100.00',
            'discount_total' => '0.00',
            'total' => '100.00',
            'idempotency_key' => (string) Str::uuid(),
            'submitted_at' => now(),
        ];
    }
}
