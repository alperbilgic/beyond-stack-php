<?php

declare(strict_types=1);

namespace Tests\Feature\Llm;

use App\Data\GapReport;
use App\Data\GoalContext;
use App\Data\LearnerContext;
use App\Enums\GoalType;
use App\Enums\InterpretationMode;
use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;
use App\Services\Llm\LlmClientInterface;
use App\Services\Llm\LlmOutageSwitch;
use App\Services\Llm\LlmUnavailableException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenAiCompatibleLlmClientTest extends TestCase
{
    private const API_KEY = 'test-key';

    private const RAW_GOAL = 'Build a Laravel task API';

    private const CATALOG = [['id' => 42, 'name' => 'Laravel', 'parent_id' => null]];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'llm.enabled' => true,
            'llm.api_key' => self::API_KEY,
            'llm.base_url' => 'https://llm.test/v1',
            'llm.model' => 'test-model',
            'llm.max_retries' => 2,
        ]);
        Http::preventStrayRequests();
    }

    public function test_disabled_config_throws_disabled_without_http(): void
    {
        config(['llm.enabled' => false]);
        Http::fake();

        $this->assertGoalFailsWith(LlmFailureReason::Disabled);
        Http::assertNothingSent();
    }

    public function test_forced_outage_throws_without_http(): void
    {
        app(LlmOutageSwitch::class)->setForced(true);
        Http::fake();

        $this->assertGoalFailsWith(LlmFailureReason::ForcedOutage);
        Http::assertNothingSent();
    }

    public function test_interpret_goal_success(): void
    {
        Http::fake(['https://llm.test/v1/chat/completions' => Http::response($this->completion($this->goalJson()))]);

        $result = app(LlmClientInterface::class)->interpretGoal(self::RAW_GOAL, self::CATALOG, self::CATALOG);

        $this->assertSame(InterpretationMode::Llm, $result->mode);
        $this->assertSame('Build a Laravel API that lists tasks.', $result->suggestedOutcome);
        $this->assertSame([42], $result->targetSkillIds);
        Http::assertSent(function (Request $request): bool {
            $data = $request->data();

            return $request->method() === 'POST'
                && $request->url() === 'https://llm.test/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer '.self::API_KEY)
                && $data['model'] === 'test-model'
                && $data['response_format'] === ['type' => 'json_object']
                && array_column($data['messages'], 'role') === ['system', 'user']
                && str_contains($data['messages'][1]['content'], self::RAW_GOAL)
                && str_contains($data['messages'][1]['content'], '42: Laravel');
        });
    }

    public function test_extract_profile_from_cv_success(): void
    {
        $cv = 'Maintained a Laravel task tracker.';
        $content = '{"skills":[],"experienceNotes":["Maintained a task tracker"],"usedFallback":false,"fallbackReason":null}';
        Http::fake(['*' => Http::response($this->completion($content))]);

        $result = app(LlmClientInterface::class)->extractProfileFromCv($cv, self::CATALOG);

        $this->assertSame(['Maintained a task tracker'], $result->experienceNotes);
        Http::assertSent(fn (Request $request): bool => str_contains($request->data()['messages'][1]['content'], $cv)
            && str_contains($request->data()['messages'][1]['content'], '42: Laravel'));
    }

    public function test_personalize_path_success_for_a_covered_gap(): void
    {
        $content = '{"steps":[],"mode":"personalized","fallbackReason":null}';
        Http::fake(['*' => Http::response($this->completion($content))]);

        $result = app(LlmClientInterface::class)->personalizePath(
            new LearnerContext(1, 'API Builder', 'Built task endpoints.', []),
            new GoalContext(1, self::RAW_GOAL, 'Return a list of tasks.', GoalType::Project, null),
            new GapReport(1, [], true, ['Built task endpoints.']),
        );

        $this->assertSame(PathGenerationMode::Personalized, $result->mode);
        $this->assertSame([], $result->steps);
        Http::assertSent(fn (Request $request): bool => str_contains($request->data()['messages'][1]['content'], 'Return a list of tasks.')
            && str_contains($request->data()['messages'][1]['content'], 'Built task endpoints.'));
    }

    public function test_retries_429_and_5xx_then_succeeds(): void
    {
        Http::fakeSequence()->pushStatus(429)->pushStatus(503)->push($this->completion($this->goalJson()));

        $result = app(LlmClientInterface::class)->interpretGoal(self::RAW_GOAL, [], self::CATALOG);

        $this->assertSame(InterpretationMode::Llm, $result->mode);
        Http::assertSentCount(3);
    }

    public function test_persistent_500_throws_transport(): void
    {
        Http::fakeSequence()->whenEmpty(Http::response(status: 500));

        $this->assertGoalFailsWith(LlmFailureReason::Transport);
        Http::assertSentCount(3);
    }

    public function test_connection_exception_throws_transport(): void
    {
        Http::fake(['*' => Http::failedConnection()]);

        $this->assertGoalFailsWith(LlmFailureReason::Transport);
    }

    public function test_malformed_json_throws_invalid_response(): void
    {
        Http::fake(['*' => Http::response($this->completion('{"rawGoal":'))]);

        $this->assertGoalFailsWith(LlmFailureReason::InvalidResponse);
        Http::assertSentCount(1);
    }

    public function test_json_wrapped_in_prose_throws_invalid_response(): void
    {
        Http::fake(['*' => Http::response($this->completion("Here is the goal:\n".$this->goalJson()))]);

        $this->assertGoalFailsWith(LlmFailureReason::InvalidResponse);
    }

    public function test_unknown_catalog_id_throws_invalid_response(): void
    {
        Http::fake(['*' => Http::response($this->completion($this->goalJson(99)))]);

        $this->assertGoalFailsWith(LlmFailureReason::InvalidResponse);
    }

    public function test_api_key_never_in_exception_message(): void
    {
        Http::fakeSequence()->push('Rejected token '.self::API_KEY, 401);

        $exception = $this->assertGoalFailsWith(LlmFailureReason::Transport);

        $this->assertStringNotContainsString(self::API_KEY, $exception->getMessage());
        $this->assertNull($exception->getPrevious());
        Http::assertSentCount(1);
    }

    private function assertGoalFailsWith(LlmFailureReason $reason): LlmUnavailableException
    {
        try {
            app(LlmClientInterface::class)->interpretGoal(self::RAW_GOAL, [], self::CATALOG);
            $this->fail('Expected LlmUnavailableException');
        } catch (LlmUnavailableException $exception) {
            $this->assertSame($reason, $exception->reason);

            return $exception;
        }
    }

    private function completion(string $content): array
    {
        return ['choices' => [['message' => ['content' => $content]]]];
    }

    private function goalJson(int $skillId = 42): string
    {
        return json_encode([
            'rawGoal' => self::RAW_GOAL,
            'suggestedOutcome' => 'Build a Laravel API that lists tasks.',
            'goalType' => 'project',
            'targetSkillIds' => [$skillId],
            'isConcrete' => true,
            'scopeNotes' => null,
            'mode' => 'llm',
            'fallbackReason' => null,
        ], JSON_THROW_ON_ERROR);
    }
}
