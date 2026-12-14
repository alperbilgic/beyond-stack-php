<?php

declare(strict_types=1);

namespace App\Services\Goals;

use App\Data\GoalContext;
use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Enums\GoalType;
use App\Enums\RequirementSource;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Goal;
use App\Models\Learner;
use App\Models\Skill;
use App\Services\Capabilities\CapabilityLibrary;

/**
 * Persists learner goals from catalog skill selections or free-text
 * descriptions, updates agreed outcomes, and builds GoalContext DTOs.
 */
final class GoalService
{
    public function __construct(
        private readonly GoalInterpreter $interpreter,
        private readonly CapabilityLibrary $capabilities,
    ) {}

    /**
     * @param  list<int>  $targetSkillIds
     * @param  list<int>  $knownSkillIds
     */
    public function createFromSkills(Learner $learner, array $targetSkillIds, array $knownSkillIds = []): Goal
    {
        $targetSkills = $this->loadSkillsInOrder($targetSkillIds);
        $knownSkills = $this->loadSkillsInOrder($knownSkillIds);

        $rawSkills = $targetSkills !== [] ? $targetSkills : $knownSkills;
        $rawInput = implode(', ', array_map(static fn (Skill $skill): string => $skill->name, $rawSkills));

        $interpretation = $this->interpreter->interpret($rawInput, $targetSkills);

        /** @var Goal */
        return $learner->getConnection()->transaction(function () use (
            $learner,
            $rawInput,
            $interpretation,
            $targetSkills,
            $knownSkills,
        ): Goal {
            foreach ($knownSkills as $skill) {
                $alreadyKnown = $learner->skills()
                    ->where('skill_id', $skill->id)
                    ->where('intent', SkillIntent::Known)
                    ->exists();

                if (! $alreadyKnown) {
                    $learner->skills()->create([
                        'skill_id' => $skill->id,
                        'custom_name' => null,
                        'level' => SkillLevel::Unknown,
                        'intent' => SkillIntent::Known,
                        'evidence_note' => null,
                    ]);
                }
            }

            $goal = $learner->goals()->create([
                'raw_input' => $rawInput,
                'agreed_outcome' => $interpretation->suggestedOutcome,
                'scope_notes' => $interpretation->scopeNotes,
                'goal_type' => $interpretation->goalType,
                'status' => GoalStatus::Draft,
                'interpretation_mode' => $interpretation->mode,
                'fallback_reason' => $interpretation->fallbackReason?->value,
            ]);

            $this->createTargetRequirements($goal, $targetSkills);

            return $goal;
        });
    }

    public function createFromDescription(Learner $learner, string $raw): Goal
    {
        $interpretation = $this->interpreter->interpret($raw, []);
        $targetSkills = ! $interpretation->isConcrete
            ? $this->loadSkillsInOrder($interpretation->targetSkillIds)
            : [];

        /** @var Goal */
        return $learner->getConnection()->transaction(function () use ($learner, $raw, $interpretation, $targetSkills): Goal {
            $goal = $learner->goals()->create([
                'raw_input' => $raw,
                'agreed_outcome' => $interpretation->suggestedOutcome,
                'scope_notes' => $interpretation->scopeNotes,
                'goal_type' => $interpretation->goalType,
                'status' => GoalStatus::Draft,
                'interpretation_mode' => $interpretation->mode,
                'fallback_reason' => $interpretation->fallbackReason?->value,
            ]);

            $this->createTargetRequirements($goal, $targetSkills);

            return $goal;
        });
    }

    public function updateOutcome(Goal $goal, string $outcome, ?string $scopeNotes = null): Goal
    {
        $goal->agreed_outcome = trim($outcome);
        $goal->scope_notes = $scopeNotes !== null && trim($scopeNotes) !== '' ? trim($scopeNotes) : null;
        $goal->save();

        return $goal->refresh();
    }

    public function context(Goal $goal): GoalContext
    {
        $agreedOutcome = $goal->agreed_outcome !== null && trim($goal->agreed_outcome) !== ''
            ? $goal->agreed_outcome
            : $goal->raw_input;

        return new GoalContext(
            $goal->id,
            $goal->raw_input,
            $agreedOutcome,
            self::goalType($goal->goal_type),
            $goal->scope_notes,
        );
    }

    /**
     * @param  list<Skill>  $targetSkills
     */
    private function createTargetRequirements(Goal $goal, array $targetSkills): void
    {
        foreach ($targetSkills as $skill) {
            $capability = $this->capabilities->genericFor($skill->name);

            $goal->requirements()->create([
                'skill_id' => $skill->id,
                'skill_proposal_id' => null,
                'custom_skill_name' => null,
                'capability_key' => $capability->key,
                'source' => RequirementSource::Target,
                'required_level' => $capability->requiredLevel,
                'reason' => $capability->reason,
                'gap_status' => GapStatus::NeedsPractice,
                'skip_reason' => null,
                'clarification_question' => null,
                'clarification_answer' => null,
                'is_essential' => $capability->essential,
            ]);
        }
    }

    /**
     * @param  list<int>  $skillIds
     * @return list<Skill>
     */
    private function loadSkillsInOrder(array $skillIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $skillIds)));
        if ($ids === []) {
            return [];
        }

        $byId = Skill::query()->whereIn('id', $ids)->get()->keyBy('id');
        $ordered = [];

        foreach ($ids as $id) {
            $skill = $byId->get($id);
            if ($skill instanceof Skill) {
                $ordered[] = $skill;
            }
        }

        return $ordered;
    }

    private static function goalType(mixed $value): GoalType
    {
        return $value instanceof GoalType ? $value : GoalType::from((string) $value);
    }
}
