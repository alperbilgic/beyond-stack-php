<?php

declare(strict_types=1);

namespace App\Services\Path;

use App\Data\GapReport;
use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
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

    /**
     * @throws LlmUnavailableException with the InvalidResponse reason
     */
    public function validate(PersonalizedPathResult $result, GapReport $gap): void
    {
        if ($result->mode !== PathGenerationMode::Personalized || $result->fallbackReason !== null) {
            $this->invalid('The result is not a personalized path.');
        }

        if ($result->steps === [] && $gap->actionable() !== []) {
            $this->invalid('The path has no steps while gap items still need practice.');
        }

        $keys = $gap->keys();
        $seen = [];
        foreach ($result->steps as $step) {
            $this->validateStep($step, $gap, $keys);

            if (isset($seen[$step->outcomeKey])) {
                $this->invalid("Outcome key [{$step->outcomeKey}] appears twice.");
            }
            $seen[$step->outcomeKey] = true;
        }
    }

    /**
     * @param  list<string>  $keys
     */
    private function validateStep(PlannedStep $step, GapReport $gap, array $keys): void
    {
        if (! in_array($step->outcomeKey, $keys, true)) {
            $this->invalid("Outcome key [{$step->outcomeKey}] is not in the gap.");
        }

        if ($step->estimatedMinutes < self::MIN_MINUTES || $step->estimatedMinutes > self::MAX_MINUTES) {
            $this->invalid("Step [{$step->outcomeKey}] has {$step->estimatedMinutes} minutes.");
        }

        foreach ([$step->skillLabel, $step->title, $step->exercise, $step->rationale, $step->completionCriterion] as $text) {
            if (trim($text) === '') {
                $this->invalid("Step [{$step->outcomeKey}] has an empty field.");
            }
        }

        if ($step->goalRequirementId !== $gap->byKey($step->outcomeKey)?->requirementId) {
            $this->invalid("Step [{$step->outcomeKey}] is linked to the wrong requirement.");
        }
    }

    private function invalid(string $message): never
    {
        throw new LlmUnavailableException(LlmFailureReason::InvalidResponse, $message);
    }
}
