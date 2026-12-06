<?php

namespace Database\Factories;

use App\Enums\TraderSource;
use App\Enums\TraderStatus;
use App\Enums\UserType;
use App\Models\TraderProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Smartlife\Locations\Models\Governorate;

/**
 * @extends Factory<TraderProfile>
 */
class TraderProfileFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->state(['type' => UserType::Trader]),
            'shop_name' => fake()->company(),
            'governorate_id' => Governorate::factory(),
            'district_id' => null,
            'district_other' => fake()->streetName(),
            'address' => fake()->streetAddress(),
            'cr_image_path' => null,
            'status' => TraderStatus::Pending,
            'source' => TraderSource::Signup,
            'submitted_at' => now(),
        ];
    }

    public function status(TraderStatus $status): static
    {
        return $this->state(fn (): array => [
            'status' => $status,
            'decided_at' => $status === TraderStatus::Pending ? null : now(),
        ]);
    }
}
