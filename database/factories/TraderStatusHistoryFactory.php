<?php

namespace Database\Factories;

use App\Enums\TraderStatus;
use App\Models\TraderProfile;
use App\Models\TraderStatusHistory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TraderStatusHistory>
 */
class TraderStatusHistoryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'trader_profile_id' => TraderProfile::factory(),
            'from_status' => null,
            'to_status' => TraderStatus::Pending,
            'reason' => null,
            'actor_id' => null,
        ];
    }
}
