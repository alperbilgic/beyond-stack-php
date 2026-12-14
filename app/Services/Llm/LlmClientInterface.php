<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Data\CvExtractionResult;
use App\Data\GapReport;
use App\Data\GoalContext;
use App\Data\GoalInterpretationResult;
use App\Data\LearnerContext;
use App\Data\PersonalizedPathResult;

/**
 * Every method throws LlmUnavailableException on any failure and never
 * returns partial data.
 */
interface LlmClientInterface
{
    /**
     * @param  list<array{id: int, name: string, parent_id: ?int}>  $catalogSkills
     *
     * @throws LlmUnavailableException
     */
    public function extractProfileFromCv(string $cvText, array $catalogSkills): CvExtractionResult;

    /**
     * @param  list<array{id: int, name: string, parent_id: ?int}>  $selectedSkills
     * @param  list<array{id: int, name: string, parent_id: ?int}>  $catalogSkills
     *
     * @throws LlmUnavailableException
     */
    public function interpretGoal(string $rawGoal, array $selectedSkills, array $catalogSkills): GoalInterpretationResult;

    /**
     * @throws LlmUnavailableException
     */
    public function personalizePath(LearnerContext $context, GoalContext $goal, GapReport $gap): PersonalizedPathResult;
}
