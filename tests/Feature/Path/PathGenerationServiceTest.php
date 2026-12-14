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
use App\Services\Path\BasicPathGenerator;
use App\Services\Path\PathGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PDO;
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
            'only a carried step' => [fn (GapReport $gap): PersonalizedPathResult => new PersonalizedPathResult(
                [self::step($gap, 'http:request-basics')],
                PathGenerationMode::Personalized,
                null,
            )],
            'actionable item left out' => [fn (GapReport $gap): PersonalizedPathResult => new PersonalizedPathResult(
                [self::step($gap, 'laravel:list-endpoint')],
                PathGenerationMode::Personalized,
                null,
            )],
            'step for a carried item' => [fn (GapReport $gap): PersonalizedPathResult => new PersonalizedPathResult(
                [self::step($gap, 'http:request-basics'), self::step($gap, 'laravel:list-endpoint'), self::step($gap, 'laravel:create-endpoint')],
                PathGenerationMode::Personalized,
                null,
            )],
            'required step marked optional' => [$with(['isOptional' => true])],
            'fallback mode from the LLM' => [fn (GapReport $gap): PersonalizedPathResult => new PersonalizedPathResult(
                [self::step($gap, 'laravel:list-endpoint')],
                PathGenerationMode::BasicFallback,
                null,
            )],
        ];
    }

    public function test_candidate_keeps_a_skipped_clarification_optional(): void
    {
        [$goal, $gap] = $this->goalWithGap(GapStatus::Uncertain, BasicPathGenerator::SKIPPED_ANSWER);
        $steps = fn (bool $introOptional): array => [
            PlannedStep::fromArray(array_merge(self::step($gap, 'http:request-basics')->toArray(), ['isOptional' => $introOptional])),
            self::step($gap, 'laravel:list-endpoint'),
            self::step($gap, 'laravel:create-endpoint'),
        ];

        FakeLlmClient::bind()->willPersonalize(new PersonalizedPathResult($steps(false), PathGenerationMode::Personalized, null));
        $required = $this->service()->candidate($goal, $gap);

        $this->assertSame(PathGenerationMode::BasicFallback, $required->mode);
        $this->assertSame(LlmFailureReason::InvalidResponse, $required->fallbackReason);
        $this->assertTrue($required->steps[0]->isOptional);

        FakeLlmClient::bind()->willPersonalize(new PersonalizedPathResult($steps(true), PathGenerationMode::Personalized, null));
        $optional = $this->service()->candidate($goal, $gap);

        $this->assertSame(PathGenerationMode::Personalized, $optional->mode);
        $this->assertSame([true, false, false], array_map(fn (PlannedStep $s): bool => $s->isOptional, $optional->steps));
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

    /**
     * Two requests generate the same goal's path at once, each on its own
     * SQLite connection to one database file. The other request has
     * inserted the active path and holds the write lock; it commits while
     * this one backs off. This request must return that path, not fail on
     * the lock and not add a second active path.
     */
    public function test_overlapping_generate_returns_the_path_the_other_request_committed(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'path-overlap-');
        $default = DB::getDefaultConnection();
        config(['database.connections.path_overlap' => array_merge(
            (array) config('database.connections.sqlite'),
            ['database' => $file],
        )]);
        DB::setDefaultConnection('path_overlap');
        $other = null;

        try {
            $this->artisan('migrate', ['--database' => 'path_overlap'])->assertSuccessful();
            [$goal, $gap] = $this->goalWithGap();
            FakeLlmClient::bind()->willPersonalize($this->personalized($gap));

            $other = new PDO('sqlite:'.$file);
            $other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $other->exec('BEGIN DEFERRED TRANSACTION');
            $other->exec(
                'INSERT INTO learning_paths (goal_id, generation_mode, fallback_reason, total_estimated_minutes, status, created_at, updated_at) '
                ."VALUES ({$goal->id}, 'personalized', NULL, 50, 'active', '2026-12-14 09:00:00', '2026-12-14 09:00:00')"
            );
            $winnerId = (int) $other->lastInsertId();

            $committed = false;
            Sleep::fake();
            Sleep::whenFakingSleep(function () use ($other, &$committed): void {
                if (! $committed) {
                    $other->exec('COMMIT');
                    $committed = true;
                }
            });

            $path = $this->service()->generate($goal, $gap);

            $this->assertTrue($committed, 'The request never backed off from the lock.');
            $this->assertSame($winnerId, $path->id);
            $this->assertSame(1, LearningPath::where('goal_id', $goal->id)->count());
            $this->assertSame(0, LearningStep::count());
        } finally {
            $other = null;
            DB::purge('path_overlap');
            DB::setDefaultConnection($default);
            @unlink($file);
        }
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
     * carry over (or take the given status and clarification answer), list
     * and create need practice, storage is excluded.
     *
     * @return array{Goal, GapReport}
     */
    private function goalWithGap(GapStatus $basics = GapStatus::CarriesOver, ?string $basicsAnswer = null): array
    {
        $outcome = 'Build a Laravel API that lists tasks and accepts a new task.';
        $goal = Goal::factory()->create([
            'raw_input' => $outcome,
            'agreed_outcome' => $outcome,
            'goal_type' => GoalType::Project,
        ]);

        $rows = [
            ['http:request-basics', 'REST API', $basics, 'Built REST endpoints with Django REST framework'],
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
                $status, $evidence, null, null, $key === 'http:request-basics' ? $basicsAnswer : null, true, $requirement->id,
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
