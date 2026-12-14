<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ProposalStatus;
use App\Enums\SkillIntent;
use App\Models\Learner;
use App\Models\SkillProposal;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SkillProposal>
 */
class SkillProposalFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'learner_id' => Learner::factory(),
            'proposed_name' => fake()->unique()->words(2, true),
            'intent' => SkillIntent::Target,
            'status' => ProposalStatus::Pending,
            'resolved_skill_id' => null,
            'reviewer_reason' => null,
        ];
    }
}
