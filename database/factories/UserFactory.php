<?php

namespace Database\Factories;

use App\Enums\TraderStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\TraderProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state: an active customer.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+9639'.fake()->unique()->numerify('########'),
            'password' => static::$password ??= Hash::make('password'),
            'type' => UserType::Customer,
            'status' => UserStatus::Active,
            'locale' => 'ar',
        ];
    }

    public function customer(): static
    {
        return $this->state(['type' => UserType::Customer]);
    }

    /**
     * A trader with a trader profile in the given status.
     */
    public function trader(TraderStatus $status = TraderStatus::Approved): static
    {
        return $this->state(['type' => UserType::Trader])
            ->afterCreating(function (User $user) use ($status): void {
                TraderProfile::factory()->for($user)->status($status)->create();
            });
    }

    public function staff(): static
    {
        return $this->state(['type' => UserType::Staff]);
    }

    public function owner(): static
    {
        return $this->state(['type' => UserType::Owner]);
    }

    /**
     * A customer or trader blocked by the store.
     */
    public function blocked(?string $reason = 'مخالفة شروط الاستخدام'): static
    {
        return $this->state([
            'status' => UserStatus::Blocked,
            'blocked_reason' => $reason,
            'blocked_at' => now(),
        ]);
    }
}
