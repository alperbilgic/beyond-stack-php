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
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use JsonException;
use stdClass;
use Throwable;

final class OpenAiCompatibleLlmClient implements LlmClientInterface
{
    public function __construct(
        private readonly LlmOutageSwitch $switch,
        private readonly LlmPromptBuilder $prompts,
        private readonly LlmResponseValidator $validator,
    ) {}

    public function extractProfileFromCv(string $cvText, array $catalogSkills): CvExtractionResult
    {
        $this->ensureAvailable();
        $response = $this->complete($this->prompts->extractProfileFromCv($cvText, $catalogSkills));

        return $this->validator->cvExtraction($response, $catalogSkills);
    }

    public function interpretGoal(string $rawGoal, array $selectedSkills, array $catalogSkills): GoalInterpretationResult
    {
        $this->ensureAvailable();
        $response = $this->complete($this->prompts->interpretGoal($rawGoal, $selectedSkills, $catalogSkills));

        return $this->validator->goalInterpretation($response, $catalogSkills, $rawGoal);
    }

    public function personalizePath(LearnerContext $context, GoalContext $goal, GapReport $gap): PersonalizedPathResult
    {
        $this->ensureAvailable();
        $response = $this->complete($this->prompts->personalizePath($context, $goal, $gap));

        return $this->validator->personalizedPath($response, $gap);
    }

    private function ensureAvailable(): void
    {
        if (! config()->boolean('llm.enabled')) {
            throw new LlmUnavailableException(LlmFailureReason::Disabled);
        }

        if ($this->switch->isForced()) {
            throw new LlmUnavailableException(LlmFailureReason::ForcedOutage);
        }
    }

    /** @param list<array{role: string, content: string}> $messages */
    private function complete(array $messages): stdClass
    {
        try {
            $response = Http::baseUrl(config()->string('llm.base_url'))
                ->withToken(config()->string('llm.api_key'))
                ->timeout(config()->integer('llm.timeout_seconds'))
                ->retry(config()->integer('llm.max_retries') + 1, 200, $this->isTransient(...), throw: false)
                ->post('/chat/completions', [
                    'model' => config()->string('llm.model'),
                    'messages' => $messages,
                    'response_format' => ['type' => 'json_object'],
                ]);
        } catch (Exception) {
            // A provider or transport exception may contain request or response data.
            throw new LlmUnavailableException(LlmFailureReason::Transport);
        }

        if (! $response->successful()) {
            throw new LlmUnavailableException(LlmFailureReason::Transport);
        }

        $content = $response->json('choices.0.message.content');
        if (! is_string($content)) {
            throw new LlmUnavailableException(LlmFailureReason::InvalidResponse);
        }

        try {
            $result = json_decode($content, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new LlmUnavailableException(LlmFailureReason::InvalidResponse);
        }

        if (! $result instanceof stdClass) {
            throw new LlmUnavailableException(LlmFailureReason::InvalidResponse);
        }

        return $result;
    }

    private function isTransient(?Throwable $exception): bool
    {
        return $exception instanceof ConnectionException
            || ($exception instanceof RequestException
                && ($exception->response->status() === 429 || $exception->response->serverError()));
    }
}
