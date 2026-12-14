<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Learner;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Learner>
 */
class LearnerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'slug' => fake()->unique()->slug(3),
            'display_name' => 'Fictional '.fake()->word(),
            'experience_summary' => null,
            'daily_budget_minutes' => null,
        ];
    }
}
