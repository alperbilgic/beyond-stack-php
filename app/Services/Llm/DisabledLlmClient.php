<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Data\CvExtractionResult;
use App\Data\GapReport;
use App\Data\GoalContext;
use App\Data\GoalInterpretationResult;
use App\Data\LearnerContext;
use App\Data\PersonalizedPathResult;
use App\Enums\LlmFailureReason;

final class DisabledLlmClient implements LlmClientInterface
{
    public function extractProfileFromCv(string $cvText, array $catalogSkills): CvExtractionResult
    {
        throw $this->unavailable();
    }

    public function interpretGoal(string $rawGoal, array $selectedSkills, array $catalogSkills): GoalInterpretationResult
    {
        throw $this->unavailable();
    }

    public function personalizePath(LearnerContext $context, GoalContext $goal, GapReport $gap): PersonalizedPathResult
    {
        throw $this->unavailable();
    }

    private function unavailable(): LlmUnavailableException
    {
        return new LlmUnavailableException(LlmFailureReason::Disabled);
    }
}
