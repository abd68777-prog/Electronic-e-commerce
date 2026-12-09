<?php

namespace Database\Factories;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AuditLog>
 */
class AuditLogFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'actor_id' => null,
            'type' => 'product',
            'action' => 'product.updated',
            'subject_type' => 'product',
            'subject_id' => fake()->numberBetween(1, 1000),
            'before' => ['is_visible' => false],
            'after' => ['is_visible' => true],
            'ip' => fake()->ipv4(),
        ];
    }
}
