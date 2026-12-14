<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\StepStatus;
use App\Models\LearningPath;
use App\Models\LearningStep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LearningStep>
 */
class LearningStepFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'learning_path_id' => LearningPath::factory(),
            'goal_requirement_id' => null,
            'outcome_key' => 'skill:'.fake()->unique()->slug(2),
            'skill_label' => fake()->words(2, true),
            'title' => fake()->sentence(4),
            'exercise' => fake()->sentence(),
            'rationale' => fake()->sentence(),
            'estimated_minutes' => 20,
            'completion_criterion' => fake()->sentence(),
            'status' => StepStatus::Pending,
            'sort_order' => 1,
            'completed_at' => null,
        ];
    }
}
