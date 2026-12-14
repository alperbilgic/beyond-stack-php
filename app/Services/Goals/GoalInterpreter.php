<?php

declare(strict_types=1);

namespace App\Services\Goals;

use App\Data\GoalInterpretationResult;
use App\Enums\GoalType;
use App\Enums\InterpretationMode;
use App\Enums\LlmFailureReason;
use App\Models\Skill;
use App\Services\Capabilities\CapabilityLibrary;
use App\Services\Catalog\SkillMatcher;
use App\Services\Llm\LlmClientInterface;
use App\Services\Llm\LlmUnavailableException;

/**
 * Interprets a learner's goal or selected target skills into an observable
 * outcome: calls the LLM first, validates its output, and falls back to the
 * capability library when the LLM is unavailable or returns invalid data.
 */
final class GoalInterpreter
{
    private const ROLE_PATTERN = '/(?<![\p{L}\p{N}_])(become|role|developer|engineer|job)(?![\p{L}\p{N}_])/iu';

    public function __construct(
        private readonly LlmClientInterface $llm,
        private readonly CapabilityLibrary $capabilities,
        private readonly SkillMatcher $matcher,
    ) {}

    /**
     * @param  list<Skill>  $selectedSkills
     */
    public function interpret(string $rawGoal, array $selectedSkills = []): GoalInterpretationResult
    {
        $uniqueSelected = $this->deduplicateSkills($selectedSkills);
        $catalogSkills = $this->catalogSkills();
        $selectedPayload = array_map(self::toSkillArray(...), $uniqueSelected);

        try {
            $result = $this->llm->interpretGoal($rawGoal, $selectedPayload, $catalogSkills);

            return $this->validateLlmResult($result, $rawGoal, $catalogSkills);
        } catch (LlmUnavailableException $e) {
            return $this->fallback($rawGoal, $uniqueSelected, $e->reason);
        }
    }

    /**
     * @param  list<array{id: int, name: string, parent_id: ?int}>  $catalogSkills
     *
     * @throws LlmUnavailableException
     */
    private function validateLlmResult(
        GoalInterpretationResult $result,
        string $rawGoal,
        array $catalogSkills,
    ): GoalInterpretationResult {
        if ($result->mode !== InterpretationMode::Llm || $result->fallbackReason !== null) {
            throw new LlmUnavailableException(LlmFailureReason::InvalidResponse);
        }

        if ($result->suggestedOutcome !== null && preg_match('/\S/u', $result->suggestedOutcome) !== 1) {
            throw new LlmUnavailableException(LlmFailureReason::InvalidResponse);
        }

        if ($result->isConcrete && $result->suggestedOutcome === null) {
            throw new LlmUnavailableException(LlmFailureReason::InvalidResponse);
        }

        if ($result->scopeNotes !== null && preg_match('/\S/u', $result->scopeNotes) !== 1) {
            throw new LlmUnavailableException(LlmFailureReason::InvalidResponse);
        }

        $catalogIds = array_fill_keys(array_column($catalogSkills, 'id'), true);
        $targetSkillIds = [];
        $seen = [];

        foreach ($result->targetSkillIds as $skillId) {
            if (! isset($catalogIds[$skillId])) {
                throw new LlmUnavailableException(LlmFailureReason::InvalidResponse);
            }

            if (! isset($seen[$skillId])) {
                $seen[$skillId] = true;
                $targetSkillIds[] = $skillId;
            }
        }

        return new GoalInterpretationResult(
            rawGoal: $rawGoal,
            suggestedOutcome: $result->suggestedOutcome !== null ? trim($result->suggestedOutcome) : null,
            goalType: $result->goalType,
            targetSkillIds: $targetSkillIds,
            isConcrete: $result->isConcrete,
            scopeNotes: $result->scopeNotes !== null ? trim($result->scopeNotes) : null,
            mode: InterpretationMode::Llm,
            fallbackReason: null,
        );
    }

    /**
     * @param  list<Skill>  $selectedSkills
     */
    private function fallback(string $rawGoal, array $selectedSkills, LlmFailureReason $reason): GoalInterpretationResult
    {
        $skills = $selectedSkills !== [] ? $selectedSkills : $this->matcher->findInText($rawGoal);
        $targetSkillIds = array_map(static fn (Skill $skill): int => (int) $skill->id, $skills);
        $skillNames = array_map(static fn (Skill $skill): string => $skill->name, $skills);

        $isConcrete = $this->capabilities->isConcreteOutcome($rawGoal);
        $suggestedOutcome = $isConcrete
            ? trim($rawGoal)
            : $this->capabilities->suggestOutcomeForSkills($skillNames);
        $goalType = $this->inferGoalType($rawGoal, $isConcrete);
        $mode = $suggestedOutcome !== null ? InterpretationMode::Basic : InterpretationMode::Manual;

        return new GoalInterpretationResult(
            rawGoal: $rawGoal,
            suggestedOutcome: $suggestedOutcome,
            goalType: $goalType,
            targetSkillIds: $targetSkillIds,
            isConcrete: $isConcrete,
            scopeNotes: null,
            mode: $mode,
            fallbackReason: $reason,
        );
    }

    private function inferGoalType(string $rawGoal, bool $isConcrete): GoalType
    {
        if (preg_match(self::ROLE_PATTERN, $rawGoal) === 1) {
            return GoalType::Role;
        }

        if ($isConcrete) {
            return GoalType::Project;
        }

        return GoalType::Stack;
    }

    /**
     * @return list<array{id: int, name: string, parent_id: ?int}>
     */
    private function catalogSkills(): array
    {
        return Skill::query()
            ->where('is_catalog', true)
            ->orderBy('id')
            ->get(['id', 'name', 'parent_id'])
            ->map(self::toSkillArray(...))
            ->values()
            ->all();
    }

    /**
     * @param  list<Skill>  $skills
     * @return list<Skill>
     */
    private function deduplicateSkills(array $skills): array
    {
        $unique = [];
        $seen = [];

        foreach ($skills as $skill) {
            $id = (int) $skill->id;
            if (! isset($seen[$id])) {
                $seen[$id] = true;
                $unique[] = $skill;
            }
        }

        return $unique;
    }

    /**
     * @return array{id: int, name: string, parent_id: ?int}
     */
    private static function toSkillArray(Skill $skill): array
    {
        return [
            'id' => (int) $skill->id,
            'name' => $skill->name,
            'parent_id' => $skill->parent_id !== null ? (int) $skill->parent_id : null,
        ];
    }
}
