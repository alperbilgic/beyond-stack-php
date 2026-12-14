<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Data\CvExtractionResult;
use App\Data\GapReport;
use App\Data\GoalContext;
use App\Data\GoalInterpretationResult;
use App\Data\LearnerContext;
use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;
use App\Services\Llm\LlmClientInterface;
use App\Services\Llm\LlmUnavailableException;

/**
 * A scripted LLM client for tests. An unconfigured method throws Disabled.
 */
final class FakeLlmClient implements LlmClientInterface
{
    private ?CvExtractionResult $extraction = null;

    private ?GoalInterpretationResult $interpretation = null;

    private ?PersonalizedPathResult $path = null;

    /** @var array<string, LlmFailureReason> keyed by method name, '*' for every method */
    private array $failures = [];

    /** @var array<string, int> */
    private array $calls = [];

    /**
     * Creates a fake and registers it as the container's LLM client.
     */
    public static function bind(): self
    {
        $fake = new self;
        app()->instance(LlmClientInterface::class, $fake);

        return $fake;
    }

    /**
     * A personalized result of the given steps, as a valid LLM answer has it:
     * personalized mode and no fallback reason. The steps are used as given,
     * so a fixture that should pass validation carries 3–5 instructions.
     */
    public static function steps(PlannedStep ...$steps): PersonalizedPathResult
    {
        return new PersonalizedPathResult(array_values($steps), PathGenerationMode::Personalized, null);
    }

    public function willExtract(CvExtractionResult $result): self
    {
        $this->extraction = $result;

        return $this;
    }

    public function willInterpret(GoalInterpretationResult $result): self
    {
        $this->interpretation = $result;

        return $this;
    }

    public function willPersonalize(PersonalizedPathResult $result): self
    {
        $this->path = $result;

        return $this;
    }

    /**
     * Makes one method fail with the reason, or every method when $method is null.
     */
    public function failWith(LlmFailureReason $reason, ?string $method = null): self
    {
        $this->failures[$method ?? '*'] = $reason;

        return $this;
    }

    public function calls(string $method): int
    {
        return $this->calls[$method] ?? 0;
    }

    public function extractProfileFromCv(string $cvText, array $catalogSkills): CvExtractionResult
    {
        return $this->respond('extractProfileFromCv', $this->extraction);
    }

    public function interpretGoal(string $rawGoal, array $selectedSkills, array $catalogSkills): GoalInterpretationResult
    {
        return $this->respond('interpretGoal', $this->interpretation);
    }

    public function personalizePath(LearnerContext $context, GoalContext $goal, GapReport $gap): PersonalizedPathResult
    {
        return $this->respond('personalizePath', $this->path);
    }

    /**
     * @template T of object
     *
     * @param  T|null  $result
     * @return T
     */
    private function respond(string $method, ?object $result): object
    {
        $this->calls[$method] = $this->calls($method) + 1;

        $reason = $this->failures[$method] ?? $this->failures['*'] ?? null;
        if ($reason !== null) {
            throw new LlmUnavailableException($reason, "Fake LLM failure for {$method}");
        }

        if ($result === null) {
            throw new LlmUnavailableException(LlmFailureReason::Disabled, "Fake LLM has no result for {$method}");
        }

        return $result;
    }
}
