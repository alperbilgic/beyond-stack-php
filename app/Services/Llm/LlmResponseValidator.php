<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Data\CvDraftSkill;
use App\Data\CvExtractionResult;
use App\Data\GapReport;
use App\Data\GoalInterpretationResult;
use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Enums\GoalType;
use App\Enums\InterpretationMode;
use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Services\Path\PlannedStepValidator;
use stdClass;

final class LlmResponseValidator
{
    /** @param list<array{id: int, name: string, parent_id: ?int}> $catalogSkills */
    public function cvExtraction(stdClass $response, array $catalogSkills): CvExtractionResult
    {
        $data = $this->fields($response, ['skills', 'experienceNotes', 'usedFallback', 'fallbackReason']);
        if ($data['usedFallback'] !== false || $data['fallbackReason'] !== null) {
            $this->invalid();
        }

        $catalogIds = array_column($catalogSkills, 'id');
        $skills = [];
        foreach ($this->list($data['skills']) as $entry) {
            $skill = $this->fields($entry, ['skillId', 'name', 'suggestedLevel', 'evidence', 'intent']);
            $id = $skill['skillId'] === null ? null : $this->catalogId($skill['skillId'], $catalogIds);
            $level = SkillLevel::tryFrom($this->text($skill['suggestedLevel'])) ?? $this->invalid();
            $intent = SkillIntent::tryFrom($this->text($skill['intent'])) ?? $this->invalid();
            $skills[] = new CvDraftSkill($id, $this->text($skill['name']), $level, $this->nullableText($skill['evidence']), $intent);
        }

        $notes = array_map($this->text(...), $this->list($data['experienceNotes']));

        return new CvExtractionResult($skills, $notes, false, null);
    }

    /** @param list<array{id: int, name: string, parent_id: ?int}> $catalogSkills */
    public function goalInterpretation(stdClass $response, array $catalogSkills, string $rawGoal): GoalInterpretationResult
    {
        $data = $this->fields($response, [
            'rawGoal', 'suggestedOutcome', 'goalType', 'targetSkillIds', 'isConcrete', 'scopeNotes', 'mode', 'fallbackReason',
        ]);
        if ($data['mode'] !== InterpretationMode::Llm->value || $data['fallbackReason'] !== null || ! is_bool($data['isConcrete'])) {
            $this->invalid();
        }

        $this->text($data['rawGoal']);
        $type = GoalType::tryFrom($this->text($data['goalType'])) ?? $this->invalid();
        $catalogIds = array_column($catalogSkills, 'id');
        $targetIds = array_map(fn (mixed $id): int => $this->catalogId($id, $catalogIds), $this->list($data['targetSkillIds']));

        return new GoalInterpretationResult(
            $rawGoal,
            $this->nullableText($data['suggestedOutcome']),
            $type,
            $targetIds,
            $data['isConcrete'],
            $this->nullableText($data['scopeNotes']),
            InterpretationMode::Llm,
            null,
        );
    }

    public function personalizedPath(stdClass $response, GapReport $gap): PersonalizedPathResult
    {
        $data = $this->fields($response, ['steps', 'mode', 'fallbackReason']);
        if ($data['mode'] !== PathGenerationMode::Personalized->value || $data['fallbackReason'] !== null) {
            $this->invalid();
        }

        $keys = $gap->keys();
        $steps = [];
        foreach ($this->list($data['steps']) as $entry) {
            $step = $this->fields($entry, [
                'outcomeKey', 'skillLabel', 'title', 'exercise', 'rationale', 'estimatedMinutes',
                'completionCriterion', 'goalRequirementId', 'isOptional', 'instructions',
            ]);
            $key = $this->text($step['outcomeKey']);
            $minutes = $step['estimatedMinutes'];
            if (! in_array($key, $keys, true) || ! is_int($minutes) || $minutes < 1 || $minutes > 240 || ! is_bool($step['isOptional'])) {
                $this->invalid();
            }

            $requirementId = $gap->byKey($key)?->requirementId;
            if ($step['goalRequirementId'] !== $requirementId) {
                $this->invalid();
            }

            $steps[] = new PlannedStep(
                $key,
                $this->text($step['skillLabel']),
                $this->text($step['title']),
                $this->text($step['exercise']),
                $this->text($step['rationale']),
                $minutes,
                $this->text($step['completionCriterion']),
                $requirementId,
                $step['isOptional'],
                $this->instructions($step['instructions']),
            );
        }

        return new PersonalizedPathResult($steps, PathGenerationMode::Personalized, null);
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function fields(mixed $value, array $keys): array
    {
        if (! $value instanceof stdClass) {
            $this->invalid();
        }

        $data = get_object_vars($value);
        if (count($data) !== count($keys) || array_diff_key(array_fill_keys($keys, true), $data) !== []) {
            $this->invalid();
        }

        return $data;
    }

    /** @return list<mixed> */
    private function list(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->invalid();
        }

        return $value;
    }

    /**
     * A JSON list of 3–5 nonblank, unnumbered strings, each trimmed of any
     * Unicode whitespace first (PlannedStep::trimInstruction).
     *
     * @return list<string>
     */
    private function instructions(mixed $value): array
    {
        $instructions = array_map(fn (mixed $entry): string => PlannedStep::trimInstruction($this->text($entry)), $this->list($value));
        if (! PlannedStepValidator::instructionsAreValid($instructions)) {
            $this->invalid();
        }

        return $instructions;
    }

    /** @param list<int> $catalogIds */
    private function catalogId(mixed $value, array $catalogIds): int
    {
        if (! is_int($value) || ! in_array($value, $catalogIds, true)) {
            $this->invalid();
        }

        return $value;
    }

    private function text(mixed $value): string
    {
        if (! is_string($value) || preg_match('/\S/u', $value) !== 1) {
            $this->invalid();
        }

        return $value;
    }

    private function nullableText(mixed $value): ?string
    {
        return $value === null ? null : $this->text($value);
    }

    private function invalid(): never
    {
        throw new LlmUnavailableException(LlmFailureReason::InvalidResponse);
    }
}
