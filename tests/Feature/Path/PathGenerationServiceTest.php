<?php

declare(strict_types=1);

namespace Tests\Feature\Path;

use App\Data\GapItem;
use App\Data\GapReport;
use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Enums\GapStatus;
use App\Enums\GoalType;
use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;
use App\Enums\PathStatus;
use App\Enums\SkillLevel;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\LearningPath;
use App\Models\LearningStep;
use App\Services\Path\PathGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

/**
 * The catalog seeder (BASE Task 4) does not exist yet on this branch, and
 * these tests need no catalog skill: requirements carry no skill_id.
 */
class PathGenerationServiceTest extends TestCase
{
    use RefreshDatabase;

    private const LLM_TITLE = 'LLM: build the list endpoint your way';

    public function test_service_uses_llm_when_valid(): void
    {
        [$goal, $gap] = $this->goalWithGap();
        FakeLlmClient::bind()->willPersonalize($this->personalized($gap));

        $path = $this->service()->generate($goal, $gap);

        $this->assertSame(PathGenerationMode::Personalized, $path->generation_mode);
        $this->assertNull($path->fallback_reason);
        $this->assertSame(PathStatus::Active, $path->status);
        $this->assertSame($goal->id, $path->goal_id);

        $steps = $path->steps()->get();
        $this->assertSame(['laravel:list-endpoint', 'laravel:create-endpoint'], $steps->pluck('outcome_key')->all());
        $this->assertSame([1, 2], $steps->pluck('sort_order')->all());
        $this->assertSame(self::LLM_TITLE, $steps[0]->title);
        $this->assertSame($gap->byKey('laravel:list-endpoint')?->requirementId, $steps[0]->goal_requirement_id);
        $this->assertSame($gap->byKey('laravel:create-endpoint')?->requirementId, $steps[1]->goal_requirement_id);
        $this->assertSame(StepStatus::Pending, $steps[0]->status);
        $this->assertNull($steps[0]->completed_at);
    }

    public function test_service_falls_back_on_failure_and_invalid_output(): void
    {
        FakeLlmClient::bind()->failWith(LlmFailureReason::Transport);
        [$goal, $gap] = $this->goalWithGap();

        $path = $this->service()->generate($goal, $gap);

        $this->assertSame(PathGenerationMode::BasicFallback, $path->generation_mode);
        $this->assertSame('transport', $path->fallback_reason);
        $this->assertSame('Port a list endpoint you have written before', $path->steps()->first()?->title);

        foreach ([
            'unknown outcome key' => ['outcomeKey' => 'laravel:delete-endpoint'],
            'zero minutes' => ['estimatedMinutes' => 0],
        ] as $label => $override) {
            [$goal, $gap] = $this->goalWithGap();
            FakeLlmClient::bind()->willPersonalize($this->personalized($gap, $override));

            $path = $this->service()->generate($goal, $gap);

            $this->assertSame(PathGenerationMode::BasicFallback, $path->generation_mode, $label);
            $this->assertSame('invalid_response', $path->fallback_reason, $label);
            $this->assertSame(
                ['laravel:list-endpoint', 'laravel:create-endpoint'],
                $path->steps()->pluck('outcome_key')->all(),
                $label,
            );
        }

        $this->assertDatabaseMissing('learning_steps', ['title' => self::LLM_TITLE]);
        $this->assertDatabaseMissing('learning_steps', ['outcome_key' => 'laravel:delete-endpoint']);
    }

    /**
     * @param  callable(GapReport): PersonalizedPathResult  $response
     */
    #[DataProvider('invalidResponses')]
    public function test_candidate_falls_back_on_plausible_but_wrong_output(callable $response): void
    {
        [$goal, $gap] = $this->goalWithGap();
        FakeLlmClient::bind()->willPersonalize($response($gap));

        $candidate = $this->service()->candidate($goal, $gap);

        $this->assertSame(PathGenerationMode::BasicFallback, $candidate->mode);
        $this->assertSame(LlmFailureReason::InvalidResponse, $candidate->fallbackReason);
        $this->assertNotContains(self::LLM_TITLE, array_map(fn (PlannedStep $s): string => $s->title, $candidate->steps));
    }

    /**
     * @return array<string, array{callable(GapReport): PersonalizedPathResult}>
     */
    public static function invalidResponses(): array
    {
        $with = fn (array $override): callable => fn (GapReport $gap): PersonalizedPathResult => self::personalized($gap, $override);

        return [
            'excluded outcome key' => [$with(['outcomeKey' => 'sql:task-storage'])],
            'minutes above 240' => [$with(['estimatedMinutes' => 241])],
            'negative minutes' => [$with(['estimatedMinutes' => -5])],
            'empty title' => [$with(['title' => '   '])],
            'empty exercise' => [$with(['exercise' => ''])],
            'empty rationale' => [$with(['rationale' => ''])],
            'empty completion criterion' => [$with(['completionCriterion' => ''])],
            'empty skill label' => [$with(['skillLabel' => ''])],
            'wrong requirement id' => [$with(['goalRequirementId' => 999999])],
            'duplicate outcome key' => [fn (GapReport $gap): PersonalizedPathResult => new PersonalizedPathResult(
                [self::step($gap, 'laravel:list-endpoint'), self::step($gap, 'laravel:list-endpoint')],
                PathGenerationMode::Personalized,
                null,
            )],
            'no steps while practice is needed' => [fn (GapReport $gap): PersonalizedPathResult => new PersonalizedPathResult(
                [],
                PathGenerationMode::Personalized,
                null,
            )],
            'fallback mode from the LLM' => [fn (GapReport $gap): PersonalizedPathResult => new PersonalizedPathResult(
                [self::step($gap, 'laravel:list-endpoint')],
                PathGenerationMode::BasicFallback,
                null,
            )],
        ];
    }

    public function test_candidate_never_persists(): void
    {
        [$goal, $gap] = $this->goalWithGap();
        FakeLlmClient::bind()->willPersonalize($this->personalized($gap));

        $candidate = $this->service()->candidate($goal, $gap);

        $this->assertSame(PathGenerationMode::Personalized, $candidate->mode);
        $this->assertSame(0, LearningPath::count());
        $this->assertSame(0, LearningStep::count());
    }

    public function test_generate_is_idempotent_per_goal(): void
    {
        [$goal, $gap] = $this->goalWithGap();
        $fake = FakeLlmClient::bind()->willPersonalize($this->personalized($gap));

        $first = $this->service()->generate($goal, $gap);
        $second = $this->service()->generate($goal->fresh() ?? $goal, $gap);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, LearningPath::where('goal_id', $goal->id)->count());
        $this->assertSame(2, LearningStep::count());
        $this->assertSame(1, $fake->calls('personalizePath'));
    }

    public function test_total_minutes_is_sum_of_steps(): void
    {
        [$goal, $gap] = $this->goalWithGap();
        FakeLlmClient::bind()->failWith(LlmFailureReason::Disabled);

        $path = $this->service()->generate($goal, $gap);

        $sum = (int) $path->steps()->sum('estimated_minutes');
        $this->assertGreaterThan(0, $sum);
        $this->assertSame($sum, $path->total_estimated_minutes);
        $this->assertSame($sum, (int) LearningPath::findOrFail($path->id)->total_estimated_minutes);
    }

    private function service(): PathGenerationService
    {
        return app(PathGenerationService::class);
    }

    /**
     * A goal with persisted requirements and a hand-built gap: HTTP basics
     * carry over, list and create need practice, storage is excluded.
     *
     * @return array{Goal, GapReport}
     */
    private function goalWithGap(): array
    {
        $outcome = 'Build a Laravel API that lists tasks and accepts a new task.';
        $goal = Goal::factory()->create([
            'raw_input' => $outcome,
            'agreed_outcome' => $outcome,
            'goal_type' => GoalType::Project,
        ]);

        $rows = [
            ['http:request-basics', 'REST API', GapStatus::CarriesOver, 'Built REST endpoints with Django REST framework'],
            ['laravel:list-endpoint', 'Laravel', GapStatus::NeedsPractice, null],
            ['laravel:create-endpoint', 'Laravel', GapStatus::NeedsPractice, null],
            ['sql:task-storage', 'SQL', GapStatus::Excluded, null],
        ];

        $items = [];
        foreach ($rows as [$key, $label, $status, $evidence]) {
            $requirement = GoalRequirement::factory()->create([
                'goal_id' => $goal->id,
                'skill_id' => null,
                'capability_key' => $key,
                'gap_status' => $status,
            ]);
            $items[] = new GapItem(
                $key, null, null, $label, SkillLevel::WorkIndependently, 'A reason grounded in the outcome.',
                $status, $evidence, null, null, null, true, $requirement->id,
            );
        }

        return [$goal, new GapReport($goal->id, $items, false, [])];
    }

    /**
     * A valid personalized result for the gap, with one field of the first step overridden.
     *
     * @param  array<string, mixed>  $override
     */
    private static function personalized(GapReport $gap, array $override = []): PersonalizedPathResult
    {
        $first = PlannedStep::fromArray(array_merge(self::step($gap, 'laravel:list-endpoint')->toArray(), $override));

        return new PersonalizedPathResult(
            [$first, self::step($gap, 'laravel:create-endpoint')],
            PathGenerationMode::Personalized,
            null,
        );
    }

    private static function step(GapReport $gap, string $key): PlannedStep
    {
        return new PlannedStep(
            $key,
            'Laravel',
            $key === 'laravel:list-endpoint' ? self::LLM_TITLE : 'LLM: accept a new task',
            'Create the endpoint in Laravel, reusing what you built with Django.',
            'Your Django endpoints carry over, so this ports them to Laravel.',
            25,
            'A request returns the expected JSON.',
            $gap->byKey($key)?->requirementId,
        );
    }
}
