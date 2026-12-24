<?php

namespace Database\Factories;

use App\Models\ProcurementEvaluation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProcurementEvaluation>
 */
class ProcurementEvaluationFactory extends Factory
{
    /**
     * Define the model's default state: every figure entered.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'month' => fake()->date('Y-m'),
            'working_days' => fake()->numberBetween(18, 24),
            'calls_per_day' => fake()->randomFloat(2, 5, 25),
            'winning_quotations' => fake()->numberBetween(0, 10),
            'winning_rate' => fake()->randomFloat(2, 0, 30),
            'unattended_calls' => fake()->numberBetween(0, 10),
        ];
    }

    /**
     * Nothing entered: every figure left to the system.
     */
    public function blank(): static
    {
        return $this->state(fn () => array_fill_keys(array_keys(ProcurementEvaluation::FIGURES), null));
    }
}
