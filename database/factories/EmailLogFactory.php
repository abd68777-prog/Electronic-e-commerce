<?php

namespace Database\Factories;

use App\Enums\EmailStatus;
use App\Models\EmailLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmailLog>
 */
class EmailLogFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => null,
            'to_email' => fake()->safeEmail(),
            'type' => 'auth.reset_password',
            'locale' => 'ar',
            'status' => EmailStatus::Queued,
            'attempts' => 0,
        ];
    }
}
