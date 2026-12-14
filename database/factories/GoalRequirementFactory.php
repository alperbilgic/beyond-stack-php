<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\GapStatus;
use App\Enums\RequirementSource;
use App\Enums\SkillLevel;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Skill;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GoalRequirement>
 */
class GoalRequirementFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'goal_id' => Goal::factory(),
            'skill_id' => Skill::factory(),
            'skill_proposal_id' => null,
            'custom_skill_name' => null,
            'capability_key' => 'skill:'.fake()->unique()->slug(2),
            'source' => RequirementSource::Outcome,
            'required_level' => SkillLevel::WorkIndependently,
            'reason' => fake()->sentence(),
            'gap_status' => GapStatus::NeedsPractice,
            'skip_reason' => null,
            'clarification_question' => null,
            'clarification_answer' => null,
            'is_essential' => false,
        ];
    }
}
