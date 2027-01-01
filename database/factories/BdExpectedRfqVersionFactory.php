<?php

namespace Database\Factories;

use App\Models\BdExpectedRfqVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BdExpectedRfqVersion>
 */
class BdExpectedRfqVersionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'expected_rfqs' => fake()->numberBetween(5, 60),
            'starts_month' => BdExpectedRfqVersion::thisMonth(),
            'set_by' => null,
        ];
    }
}
