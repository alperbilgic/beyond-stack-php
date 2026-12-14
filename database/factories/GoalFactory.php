<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\GoalStatus;
use App\Enums\GoalType;
use App\Models\Goal;
use App\Models\Learner;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Goal>
 */
class GoalFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'learner_id' => Learner::factory(),
            'raw_input' => fake()->sentence(),
            'agreed_outcome' => fake()->sentence(),
            'scope_notes' => null,
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Draft,
            'interpretation_mode' => null,
            'fallback_reason' => null,
        ];
    }
}
