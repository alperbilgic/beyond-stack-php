<?php

declare(strict_types=1);

namespace App\Services\Path;

use App\Data\GapItem;
use App\Data\GapReport;
use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Enums\GapStatus;
use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;
use App\Services\Llm\LlmUnavailableException;

/**
 * Checks a personalized path against the gap it was built for. A plausible
 * but wrong plan fails exactly like a network error (decisions D5 and D16).
 */
final class PlannedStepValidator
{
    private const MIN_MINUTES = 1;

    private const MAX_MINUTES = 240;

    /** Fewest instructions a newly generated step carries. */
    public const MIN_INSTRUCTIONS = 3;

    /** Most instructions a newly generated step carries. */
    public const MAX_INSTRUCTIONS = 5;

    /**
     * An instruction that numbers or bullets itself, with or without a space
     * after the marker: "1. ", "2)", "(3)", "-", "*", "+", "•" and other
     * bullet glyphs, or a dash, after any blank characters (NUL included).
     * The list is ordered already.
     */
    public const NUMBERED_INSTRUCTION = '/^'.PlannedStep::INSTRUCTION_BLANK.'*(\(?\d+[.):]|[-*+\x{2022}\x{2023}\x{2043}\x{2219}\x{25AA}\x{25AB}\x{25B8}\x{25BA}\x{25CB}\x{25CF}\x{25E6}\x{25A0}\x{25A1}\x{2013}\x{2014}\x{00B7}])/u';

    /**
     * True for 3–5 trimmed, nonblank, unnumbered strings. Trimmed means
     * PlannedStep::trimInstruction() leaves the entry unchanged, so an entry
     * of non-breaking spaces alone is blank.
     *
     * A marker check is a heuristic: it rejects entries that start with a
     * number followed by ".", ")" or ":", or with a bullet or dash.
     *
     * @param  array<mixed>  $instructions
     */
    public static function instructionsAreValid(array $instructions): bool
    {
        if (! array_is_list($instructions)
            || count($instructions) < self::MIN_INSTRUCTIONS
            || count($instructions) > self::MAX_INSTRUCTIONS) {
            return false;
        }

        foreach ($instructions as $instruction) {
            if (! is_string($instruction)
                || $instruction === ''
                || PlannedStep::trimInstruction($instruction) !== $instruction
                || preg_match(self::NUMBERED_INSTRUCTION, $instruction) === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * The path must cover the actionable gap exactly: one step per
     * NeedsPractice or Uncertain item, none for carried or excluded ones.
     * Only a skipped clarification gives an optional step.
     *
     * @throws LlmUnavailableException with the InvalidResponse reason
     */
    public function validate(PersonalizedPathResult $result, GapReport $gap): void
    {
        if ($result->mode !== PathGenerationMode::Personalized || $result->fallbackReason !== null) {
            $this->invalid('The result is not a personalized path.');
        }

        $actionable = [];
        foreach ($gap->actionable() as $item) {
            $actionable[$item->capabilityKey] = $item;
        }

        $seen = [];
        foreach ($result->steps as $step) {
            $item = $actionable[$step->outcomeKey] ?? null;
            if ($item === null) {
                $this->invalid("Outcome key [{$step->outcomeKey}] is not an actionable gap item.");
            }
            if (isset($seen[$step->outcomeKey])) {
                $this->invalid("Outcome key [{$step->outcomeKey}] appears twice.");
            }
            $seen[$step->outcomeKey] = true;

            $this->validateStep($step, $item);
        }

        $missing = array_diff(array_keys($actionable), array_keys($seen));
        if ($missing !== []) {
            $this->invalid('The path leaves out ['.implode(', ', $missing).'].');
        }
    }

    private function validateStep(PlannedStep $step, GapItem $item): void
    {
        if ($step->estimatedMinutes < self::MIN_MINUTES || $step->estimatedMinutes > self::MAX_MINUTES) {
            $this->invalid("Step [{$step->outcomeKey}] has {$step->estimatedMinutes} minutes.");
        }

        foreach ([$step->skillLabel, $step->title, $step->exercise, $step->rationale, $step->completionCriterion] as $text) {
            if (trim($text) === '') {
                $this->invalid("Step [{$step->outcomeKey}] has an empty field.");
            }
        }

        if (! self::instructionsAreValid($step->instructions)) {
            $this->invalid("Step [{$step->outcomeKey}] needs 3 to 5 trimmed, nonblank, unnumbered instructions.");
        }

        if ($step->goalRequirementId !== $item->requirementId) {
            $this->invalid("Step [{$step->outcomeKey}] is linked to the wrong requirement.");
        }

        $skipped = $item->status === GapStatus::Uncertain && $item->clarificationAnswer === BasicPathGenerator::SKIPPED_ANSWER;
        if ($step->isOptional !== $skipped) {
            $this->invalid($skipped
                ? "Step [{$step->outcomeKey}] must stay optional: the learner skipped its question."
                : "Step [{$step->outcomeKey}] is required work but is marked optional.");
        }
    }

    private function invalid(string $message): never
    {
        throw new LlmUnavailableException(LlmFailureReason::InvalidResponse, $message);
    }
}
