<?php

declare(strict_types=1);

namespace App\Services\Path;

use App\Data\GapItem;
use App\Data\GapReport;
use App\Data\GoalContext;
use App\Data\LearnerContext;
use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Enums\ExerciseVariant;
use App\Enums\GapStatus;
use App\Enums\GoalType;
use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;
use App\Services\Capabilities\Capability;
use App\Services\Capabilities\CapabilityLibrary;
use LogicException;

/**
 * Builds a usable, ordered path from the confirmed gap without an LLM
 * (decisions D5 and D16): one step per actionable gap item, with the
 * exercise variant chosen from the learner's evidence.
 */
final class BasicPathGenerator
{
    /** The stored clarification answer when the learner skipped the question. */
    public const SKIPPED_ANSWER = 'skipped';

    private const REQUEST_BASICS = 'http:request-basics';

    /** Minutes cap for a generic target-skill step on a Role or Stack goal. */
    private const GENERIC_TARGET_MINUTES = 30;

    private const DEFAULT_PORT_EVIDENCE = 'You have built endpoints before';

    /** Introduces the learner's evidence after an intro step's target sentence. */
    private const INTRO_EVIDENCE_PREFIX = 'Builds on your experience: ';

    public function __construct(private readonly CapabilityLibrary $library) {}

    public function generate(GapReport $gap, GoalContext $goal, LearnerContext $learner, ?LlmFailureReason $reason): PersonalizedPathResult
    {
        $carriedBasics = $gap->byKey(self::REQUEST_BASICS);
        if ($carriedBasics?->status !== GapStatus::CarriesOver) {
            $carriedBasics = null;
        }

        $steps = [];
        foreach ($this->ordered($gap->actionable()) as $item) {
            $steps[] = $this->step($item, $this->capabilityFor($item, $goal), $goal, $carriedBasics);
        }

        return new PersonalizedPathResult($steps, PathGenerationMode::BasicFallback, $reason);
    }

    /**
     * Curated capabilities first, in library order (which respects their
     * prerequisites), then generic and custom items in gap order.
     *
     * @param  list<GapItem>  $items
     * @return list<GapItem>
     */
    private function ordered(array $items): array
    {
        $rank = [];
        foreach ($this->library->all() as $index => $capability) {
            $rank[$capability->key] = $index;
        }

        $positioned = [];
        foreach ($items as $position => $item) {
            $positioned[] = [$rank[$item->capabilityKey] ?? PHP_INT_MAX, $position, $item];
        }
        usort($positioned, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(fn (array $entry): GapItem => $entry[2], $positioned);
    }

    private function capabilityFor(GapItem $item, GoalContext $goal): Capability
    {
        if ($this->library->has($item->capabilityKey)) {
            return $this->library->get($item->capabilityKey);
        }

        if ($item->customSkillName !== null) {
            return $this->library->customFor($item->customSkillName, $goal->agreedOutcome);
        }

        return $this->library->genericFor($item->skillLabel);
    }

    private function step(GapItem $item, Capability $capability, GoalContext $goal, ?GapItem $carriedBasics): PlannedStep
    {
        $isGenericTarget = ! $this->library->has($item->capabilityKey) && $item->customSkillName === null;
        $cappedTarget = $isGenericTarget && in_array($goal->goalType, [GoalType::Role, GoalType::Stack], true);

        $skipped = $item->status === GapStatus::Uncertain && $item->clarificationAnswer === self::SKIPPED_ANSWER;

        $template = match (true) {
            $cappedTarget => $capability->exercise(ExerciseVariant::Practice),
            $item->capabilityKey === self::REQUEST_BASICS, $skipped => $capability->exercise(ExerciseVariant::Intro),
            $carriedBasics !== null => $capability->exercise(ExerciseVariant::Port),
            default => null,
        } ?? $capability->exercise(ExerciseVariant::Practice)
            ?? throw new LogicException("Capability [{$capability->key}] has no practice exercise.");

        $minutes = $cappedTarget ? min($template->minutes, self::GENERIC_TARGET_MINUTES) : $template->minutes;
        $evidence = $template->variant === ExerciseVariant::Port ? $this->evidenceClause($carriedBasics, $item) : '';
        $rationale = strtr($template->rationale, ['{evidence}' => $evidence, '{skill}' => $item->skillLabel]);

        // The target leads; the learner's experience follows as a short note.
        $introEvidence = rtrim(trim((string) $item->evidence), '. ');
        if ($template->variant === ExerciseVariant::Intro && $introEvidence !== '') {
            $rationale .= ' '.self::INTRO_EVIDENCE_PREFIX.$introEvidence.'.';
        }

        return new PlannedStep(
            $item->capabilityKey,
            $item->skillLabel,
            ($skipped ? 'Optional: ' : '').$template->title,
            $template->exercise,
            $rationale,
            $minutes,
            $template->completionCriterion,
            $item->requirementId,
            $skipped,
            $template->instructions,
        );
    }

    /**
     * The port rationale ends with {evidence} as a short transfer note: the
     * carried HTTP item's evidence, else the item's own, capitalized.
     */
    private function evidenceClause(?GapItem $carriedBasics, GapItem $item): string
    {
        foreach ([$carriedBasics?->evidence, $item->evidence] as $evidence) {
            $clause = rtrim(trim((string) $evidence), '. ');
            if ($clause !== '') {
                return mb_strtoupper(mb_substr($clause, 0, 1)).mb_substr($clause, 1);
            }
        }

        return self::DEFAULT_PORT_EVIDENCE;
    }
}
