<?php

namespace Database\Factories;

use App\Models\AdminNotification;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AdminNotification>
 */
class AdminNotificationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => 'order.created',
            'subject_type' => 'order',
            'subject_id' => fake()->numberBetween(1, 1000),
            'data' => ['number' => 'SL-10001'],
        ];
    }
}
