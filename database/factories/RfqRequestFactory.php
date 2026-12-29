<?php

namespace Database\Factories;

use App\Models\RfqRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RfqRequest>
 */
class RfqRequestFactory extends Factory
{
    /**
     * Define the model's default state: waiting for an answer.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'rfq_count' => fake()->numberBetween(1, 5),
            'reason' => fake()->optional()->sentence(),
            'pending_when_asked' => fake()->numberBetween(0, 3),
            'status' => RfqRequest::PENDING,
        ];
    }

    /**
     * Approved by $by (someone made, if not given), for as many as were asked.
     */
    public function approved(?User $by = null): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => RfqRequest::APPROVED,
            'approved_count' => $attributes['rfq_count'],
            'response' => fake()->sentence(),
            'responded_by' => $by ?? User::factory(),
            'responded_at' => now(),
        ]);
    }

    /**
     * Declined by $by (someone made, if not given).
     */
    public function declined(?User $by = null): static
    {
        return $this->state(fn () => [
            'status' => RfqRequest::DECLINED,
            'response' => fake()->sentence(),
            'responded_by' => $by ?? User::factory(),
            'responded_at' => now(),
        ]);
    }
}
