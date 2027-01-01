<?php

namespace Database\Factories;

use App\Models\BdExpectedRfq;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BdExpectedRfq>
 */
class BdExpectedRfqFactory extends Factory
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
            'month' => CarbonImmutable::now(Setting::timezone())->format('Y-m'),
            'expected_rfqs' => fake()->numberBetween(5, 60),
            'set_by' => null,
        ];
    }
}
