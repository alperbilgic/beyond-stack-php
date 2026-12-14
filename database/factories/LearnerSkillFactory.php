<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\Skill;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LearnerSkill>
 */
class LearnerSkillFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'learner_id' => Learner::factory(),
            'skill_id' => Skill::factory(),
            'custom_name' => null,
            'level' => SkillLevel::Unknown,
            'intent' => SkillIntent::Known,
            'evidence_note' => null,
        ];
    }
}
