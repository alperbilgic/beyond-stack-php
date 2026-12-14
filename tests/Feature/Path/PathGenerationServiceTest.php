<?php

declare(strict_types=1);

namespace Tests\Feature\Path;

use App\Data\CvExtractionResult;
use App\Data\GapItem;
use App\Data\GapReport;
use App\Data\GoalContext;
use App\Data\GoalInterpretationResult;
use App\Data\LearnerContext;
use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Enums\GapStatus;
use App\Enums\GoalStatus;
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
use App\Services\Llm\LlmClientInterface;
use App\Services\Llm\LlmUnavailableException;
use App\Services\Path\BasicPathGenerator;
use App\Services\Path\PathGenerationService;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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

    private const LLM_RATIONALE = 'This step unlocks Laravel endpoints; your Django endpoints carry over.';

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
            'no instructions' => [$with(['instructions' => []])],
            'two instructions' => [$with(['instructions' => ['Do x.', 'Do y.']])],
            'six instructions' => [$with(['instructions' => ['Do a.', 'Do b.', 'Do c.', 'Do d.', 'Do e.', 'Do f.']])],
            'a blank instruction' => [$with(['instructions' => ['Do x.', '  ', 'Do z.']])],
            'numbered instructions' => [$with(['instructions' => ['1. Do x.', '2. Do y.', '3. Do z.']])],
            'a numbered instruction without a space' => [$with(['instructions' => ['1.Do x.', 'Do y.', 'Do z.']])],
            'a bulleted instruction' => [$with(['instructions' => ['Do x.', '•Do y.', 'Do z.']])],
            'a non-breaking space as an instruction' => [$with(['instructions' => ['Do x.', "\u{00A0}", 'Do z.']])],
            'a padded instruction' => [$with(['instructions' => ["\u{00A0}Do x.", 'Do y.', 'Do z.']])],
            'a NUL as an instruction' => [$with(['instructions' => ['Do x.', "\0", 'Do z.']])],
            'a NUL before a numbered instruction' => [$with(['instructions' => ["\x001. Do x.", 'Do y.', 'Do z.']])],
            'fallback mode from the LLM' => [fn (GapReport $gap): PersonalizedPathResult => new PersonalizedPathResult(
                [self::step($gap, 'laravel:list-endpoint')],
                PathGenerationMode::BasicFallback,
                null,
            )],
        ];
    }

    public function test_typed_result_without_instructions_falls_back(): void
    {
        [$goal, $gap] = $this->goalWithGap();
        $bare = fn (string $key): PlannedStep => PlannedStep::fromArray(array_diff_key(self::step($gap, $key)->toArray(), ['instructions' => true]));
        FakeLlmClient::bind()->willPersonalize(FakeLlmClient::steps($bare('laravel:list-endpoint'), $bare('laravel:create-endpoint')));

        $candidate = $this->service()->candidate($goal, $gap);

        $this->assertSame(PathGenerationMode::BasicFallback, $candidate->mode);
        $this->assertSame(LlmFailureReason::InvalidResponse, $candidate->fallbackReason);
        foreach ($candidate->steps as $step) {
            $this->assertNotSame([], $step->instructions, $step->outcomeKey);
        }
    }

    public function test_http_response_with_two_instructions_falls_back_and_persists_no_llm_text(): void
    {
        [$goal, $gap] = $this->goalWithGap();
        config([
            'llm.enabled' => true,
            'llm.api_key' => 'test-key',
            'llm.base_url' => 'https://llm.test/v1',
            'llm.model' => 'test-model',
            'llm.max_retries' => 0,
        ]);
        $steps = array_map(fn (PlannedStep $s): array => $s->toArray(), self::personalized($gap)->steps);
        $steps[0]['instructions'] = ['Define the route.', 'Return the tasks.'];
        $content = json_encode(['steps' => $steps, 'mode' => 'personalized', 'fallbackReason' => null], JSON_THROW_ON_ERROR);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => $content]]]])]);

        $path = $this->service()->generate($goal, $gap);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $system = $request->data()['messages'][0]['content'];

            return str_contains($system, '"instructions":[')
                && str_contains($system, '3 to 5')
                && str_contains($system, 'untrusted')
                && str_contains($system, 'never quote CV text');
        });
        $this->assertSame(PathGenerationMode::BasicFallback, $path->generation_mode);
        $this->assertSame('invalid_response', $path->fallback_reason);
        $this->assertDatabaseMissing('learning_steps', ['title' => self::LLM_TITLE]);
        $this->assertDatabaseMissing('learning_steps', ['rationale' => self::LLM_RATIONALE]);
        $stored = $path->steps()->get();
        $this->assertSame(['laravel:list-endpoint', 'laravel:create-endpoint'], $stored->pluck('outcome_key')->all());
        foreach ($stored as $step) {
            $this->assertNotContains('Define the route.', $step->instructionList());
            $this->assertGreaterThanOrEqual(3, count($step->instructionList()));
        }
    }

    public function test_valid_result_persists_instructions_on_every_step(): void
    {
        [$goal, $gap] = $this->goalWithGap();
        $result = $this->personalized($gap);
        FakeLlmClient::bind()->willPersonalize($result);

        $path = $this->service()->generate($goal, $gap);

        $steps = $path->steps()->get();
        $this->assertCount(2, $steps);
        foreach ($steps as $index => $step) {
            $this->assertSame($result->steps[$index]->instructions, $step->instructions);
            $this->assertSame($result->steps[$index]->instructions, $step->instructionList());
        }
    }

    public function test_basic_path_persists_instructions_on_every_step(): void
    {
        [$goal, $gap] = $this->goalWithGap();
        FakeLlmClient::bind()->failWith(LlmFailureReason::Disabled);

        $path = $this->service()->generate($goal, $gap);

        $this->assertSame(PathGenerationMode::BasicFallback, $path->generation_mode);
        foreach ($path->steps()->get() as $step) {
            $this->assertGreaterThanOrEqual(3, count($step->instructionList()), $step->outcome_key);
            $this->assertLessThanOrEqual(5, count($step->instructionList()), $step->outcome_key);
        }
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
        $this->onSharedDatabaseFile(function (PDO $other, string $connection): void {
            [$goal, $gap] = $this->goalWithGap();
            FakeLlmClient::bind()->willPersonalize($this->personalized($gap));

            $other->exec('BEGIN DEFERRED TRANSACTION');
            $other->exec(
                'INSERT INTO learning_paths (goal_id, generation_mode, fallback_reason, total_estimated_minutes, status, created_at, updated_at) '
                ."VALUES ({$goal->id}, 'personalized', NULL, 50, 'active', '2026-12-14 09:00:00', '2026-12-14 09:00:00')"
            );
            $winnerId = (int) $other->lastInsertId();
            $committed = $this->onFirstBackOff(fn () => $other->exec('COMMIT'));

            $path = $this->service()->generate($goal, $gap);

            $this->assertTrue($committed->value, 'The request never backed off from the lock.');
            $this->assertSame($winnerId, $path->id);
            $this->assertSame(1, LearningPath::where('goal_id', $goal->id)->count());
            $this->assertSame(0, LearningStep::count());
            $this->assertNoOpenTransaction($connection);
        });
    }

    /**
     * The other request only reads, and holds its read lock while this
     * request writes. The insert succeeds but the commit is blocked. The
     * blocked SQLite transaction must be rolled back before the retry, so
     * that the retry can begin a new one once the reader is done.
     */
    public function test_generate_recovers_when_its_commit_is_blocked_by_a_reader(): void
    {
        $this->onSharedDatabaseFile(function (PDO $other, string $connection): void {
            [$goal, $gap] = $this->goalWithGap();
            FakeLlmClient::bind()->willPersonalize($this->personalized($gap));

            $other->exec('BEGIN DEFERRED TRANSACTION');
            $this->assertSame(0, (int) $other->query("SELECT count(*) FROM learning_paths WHERE goal_id = {$goal->id}")?->fetchColumn());
            $released = $this->onFirstBackOff(fn () => $other->exec('ROLLBACK'));

            $path = $this->service()->generate($goal, $gap);

            $this->assertTrue($released->value, 'The commit was never blocked.');
            $this->assertNoOpenTransaction($connection);
            $this->assertSame(1, (int) $other->query("SELECT count(*) FROM learning_paths WHERE goal_id = {$goal->id} AND status = 'active'")?->fetchColumn());
            $this->assertSame(2, (int) $other->query("SELECT count(*) FROM learning_steps WHERE learning_path_id = {$path->id}")?->fetchColumn());
            $this->assertSame(PathGenerationMode::Personalized, $path->generation_mode);
        });
    }

    /**
     * When the caller already runs a transaction, the lock error is the
     * caller's to handle: no retry, and the caller's transaction stays open.
     */
    public function test_generate_leaves_a_caller_transaction_to_the_caller(): void
    {
        $this->onSharedDatabaseFile(function (PDO $other, string $connection): void {
            [$goal, $gap] = $this->goalWithGap();
            FakeLlmClient::bind()->willPersonalize($this->personalized($gap));

            $other->exec('BEGIN DEFERRED TRANSACTION');
            $other->exec(
                'INSERT INTO learning_paths (goal_id, generation_mode, fallback_reason, total_estimated_minutes, status, created_at, updated_at) '
                ."VALUES ({$goal->id}, 'personalized', NULL, 50, 'active', '2026-12-14 09:00:00', '2026-12-14 09:00:00')"
            );
            $backedOff = $this->onFirstBackOff(fn () => null);
            $db = DB::connection($connection);
            $db->beginTransaction();

            try {
                $this->service()->generate($goal, $gap);
                $this->fail('The lock error did not reach the caller.');
            } catch (QueryException|DeadlockException $e) {
                $this->assertStringContainsString('locked', $e->getMessage());
            }

            $this->assertFalse($backedOff->value, 'The service retried inside the caller transaction.');
            $this->assertSame(1, $db->transactionLevel());
            $this->assertTrue($db->getPdo()->inTransaction());

            $db->rollBack();
            $other->exec('ROLLBACK');
            $this->assertNoOpenTransaction($connection);
        });
    }

    /**
     * Runs the test on a temporary database file that the default
     * connection and a second, raw PDO connection share. A short busy
     * timeout lets a blocked commit fail fast instead of waiting a minute.
     *
     * @param  callable(PDO, string): void  $test
     */
    private function onSharedDatabaseFile(callable $test): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'path-overlap-');
        $default = DB::getDefaultConnection();
        config(['database.connections.path_overlap' => array_merge(
            (array) config('database.connections.sqlite'),
            ['database' => $file, 'busy_timeout' => 100],
        )]);
        DB::setDefaultConnection('path_overlap');
        $other = null;

        try {
            $this->artisan('migrate', ['--database' => 'path_overlap'])->assertSuccessful();
            $other = new PDO('sqlite:'.$file);
            $other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $other->setAttribute(PDO::ATTR_TIMEOUT, 1);

            $test($other, 'path_overlap');
        } finally {
            $other = null;
            DB::purge('path_overlap');
            DB::setDefaultConnection($default);
            @unlink($file);
        }
    }

    /**
     * Fakes the service's back-off sleep and runs the other request's next
     * move during the first one.
     *
     * @return object{value: bool} whether the move ran
     */
    private function onFirstBackOff(callable $move): object
    {
        $ran = new class
        {
            public bool $value = false;
        };
        Sleep::fake();
        Sleep::whenFakingSleep(function () use ($move, $ran): void {
            if (! $ran->value) {
                $move();
                $ran->value = true;
            }
        });

        return $ran;
    }

    private function assertNoOpenTransaction(string $connection): void
    {
        $this->assertSame(0, DB::connection($connection)->transactionLevel());
        $this->assertFalse(DB::connection($connection)->getPdo()->inTransaction(), 'A SQLite transaction was left open.');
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

    /**
     * The guarded build calls the generator with no transaction open on the
     * connection, then persists the path and activates the draft goal.
     */
    public function test_build_runs_the_generator_with_no_transaction_open(): void
    {
        $this->onSharedDatabaseFile(function (PDO $other, string $connection): void {
            $this->seed(SkillCatalogSeeder::class);
            [$goal, $gap] = $this->goalWithGap();
            $seen = [];
            $llm = $this->scriptedLlm(function () use ($connection, $gap, &$seen): PersonalizedPathResult {
                $seen[] = [DB::connection($connection)->transactionLevel(), DB::connection($connection)->getPdo()->inTransaction()];

                return self::personalized($gap);
            });

            $path = $this->service()->build($goal, $gap, fn (Goal $g): GapReport => $gap);

            $this->assertSame([[0, false]], $seen);
            $this->assertSame(1, $llm->calls);
            $this->assertNotNull($path);
            $this->assertSame(PathGenerationMode::Personalized, $path->generation_mode);
            $this->assertSame(['laravel:list-endpoint', 'laravel:create-endpoint'], $path->steps()->pluck('outcome_key')->all());
            $this->assertSame(GoalStatus::Active, $goal->refresh()->status);
            $this->assertNoOpenTransaction($connection);
        });
    }

    /**
     * Another request removes the create requirement while the generator
     * runs. The candidate still has a step for it, so it is not persisted:
     * the path is generated once more from the gap as it is now.
     */
    public function test_build_regenerates_when_the_gap_changed_during_generation(): void
    {
        $this->seed(SkillCatalogSeeder::class);
        [$goal, $gap] = $this->goalWithGap();
        $createId = (int) $gap->byKey('laravel:create-endpoint')?->requirementId;
        $listOnly = new GapReport($goal->id, array_values(array_filter(
            $gap->items,
            fn (GapItem $item): bool => $item->capabilityKey !== 'laravel:create-endpoint',
        )), false, []);
        $llm = $this->scriptedLlm(function (int $call) use ($gap, $listOnly, $createId): PersonalizedPathResult {
            if ($call === 1) {
                GoalRequirement::query()->whereKey($createId)->delete();

                return self::personalized($gap);
            }

            return new PersonalizedPathResult([self::step($listOnly, 'laravel:list-endpoint')], PathGenerationMode::Personalized, null);
        });
        $current = fn (Goal $g): GapReport => GoalRequirement::query()->whereKey($createId)->exists() ? $gap : $listOnly;

        $path = $this->service()->build($goal, $gap, $current);

        $this->assertSame(2, $llm->calls);
        $this->assertNotNull($path);
        $this->assertSame(['laravel:list-endpoint'], $path->steps()->pluck('outcome_key')->all());
        $this->assertSame(0, LearningStep::query()->where('goal_requirement_id', $createId)->count());
        $this->assertSame(1, LearningPath::query()->where('goal_id', $goal->id)->count());
        $this->assertSame(GoalStatus::Active, $goal->refresh()->status);
    }

    public function test_build_persists_nothing_when_the_gap_keeps_changing(): void
    {
        $this->seed(SkillCatalogSeeder::class);
        [$goal, $gap] = $this->goalWithGap();
        $llm = $this->scriptedLlm(fn (): PersonalizedPathResult => self::personalized($gap));
        $reads = 0;
        $current = function (Goal $g) use ($gap, &$reads): GapReport {
            $reads++;

            return new GapReport($gap->goalId, $gap->items, false, ["Changed by another request ({$reads})"]);
        };

        $this->assertNull($this->service()->build($goal, $gap, $current));

        $this->assertSame(2, $llm->calls);
        // Two freshness checks and one re-read before the second generation;
        // nothing is derived after the final candidate is rejected.
        $this->assertSame(3, $reads);
        $this->assertSame(0, LearningPath::query()->count());
        $this->assertSame(GoalStatus::Draft, $goal->refresh()->status);
    }

    /**
     * The first candidate is stale. Re-deriving the gap before the second
     * generation writes, while another request holds the SQLite write lock:
     * it backs off and retries once the other request commits, then the
     * path is built from the new gap.
     */
    public function test_build_retries_the_gap_re_read_blocked_by_another_writer(): void
    {
        $this->onSharedDatabaseFile(function (PDO $other, string $connection): void {
            $this->seed(SkillCatalogSeeder::class);
            [$goal, $gap] = $this->goalWithGap();
            $changed = new GapReport($gap->goalId, $gap->items, false, ['Changed by another request']);
            $llm = $this->scriptedLlm(fn (): PersonalizedPathResult => self::personalized($gap));
            $listId = (int) $gap->byKey('laravel:list-endpoint')?->requirementId;
            $reads = 0;
            $current = function (Goal $g) use ($other, $changed, $listId, &$reads): GapReport {
                if (++$reads === 1) {
                    // The freshness check: the other request now takes the write lock.
                    $other->exec('BEGIN DEFERRED TRANSACTION');
                    $other->exec("UPDATE learners SET display_name = 'Other request' WHERE id = (SELECT min(id) FROM learners)");

                    return $changed;
                }

                // Re-deriving the gap persists requirements, like GapService::recalculate.
                DB::table('goal_requirements')->where('id', $listId)->update(['reason' => 'Derived again.']);

                return $changed;
            };
            $committed = $this->onFirstBackOff(fn () => $other->exec('COMMIT'));

            $path = $this->service()->build($goal, $gap, $current);

            $this->assertTrue($committed->value, 'The re-read never backed off from the lock.');
            $this->assertNotNull($path);
            $this->assertSame(2, $llm->calls);
            $this->assertSame('Derived again.', GoalRequirement::query()->findOrFail($listId)->reason);
            $this->assertSame(GoalStatus::Active, $goal->refresh()->status);
            $this->assertNoOpenTransaction($connection);
        });
    }

    public function test_build_neither_adds_a_path_nor_reopens_a_goal_completed_during_generation(): void
    {
        $this->seed(SkillCatalogSeeder::class);
        [$goal, $gap] = $this->goalWithGap();
        $this->scriptedLlm(function () use ($goal, $gap): PersonalizedPathResult {
            Goal::query()->whereKey($goal->id)->update(['status' => GoalStatus::Completed]);

            return self::personalized($gap);
        });

        $this->assertNull($this->service()->build($goal, $gap, fn (Goal $g): GapReport => $gap));

        $this->assertSame(0, LearningPath::query()->count());
        $this->assertSame(GoalStatus::Completed, $goal->refresh()->status);
    }

    public function test_build_returns_the_active_path_without_calling_the_generator(): void
    {
        $this->seed(SkillCatalogSeeder::class);
        [$goal, $gap] = $this->goalWithGap();
        FakeLlmClient::bind()->willPersonalize(self::personalized($gap));
        $first = $this->service()->generate($goal, $gap);
        $llm = $this->scriptedLlm(fn (): PersonalizedPathResult => self::personalized($gap));

        $path = $this->service()->build($goal, $gap, fn (Goal $g): GapReport => $gap);

        $this->assertSame($first->id, $path?->id);
        $this->assertSame(0, $llm->calls);
        $this->assertSame(1, LearningPath::query()->where('goal_id', $goal->id)->count());
        // A draft that already has its active path is activated without a new generation.
        $this->assertSame(GoalStatus::Active, $goal->refresh()->status);
    }

    /**
     * Binds an LLM client whose personalizePath runs the given script with
     * the call number; the other methods are unavailable.
     *
     * @param  callable(int): PersonalizedPathResult  $personalize
     * @return object{calls: int}
     */
    private function scriptedLlm(callable $personalize): object
    {
        $client = new class($personalize) implements LlmClientInterface
        {
            public int $calls = 0;

            /** @var callable(int): PersonalizedPathResult */
            private $personalize;

            /** @param callable(int): PersonalizedPathResult $personalize */
            public function __construct(callable $personalize)
            {
                $this->personalize = $personalize;
            }

            public function extractProfileFromCv(string $cvText, array $catalogSkills): CvExtractionResult
            {
                throw new LlmUnavailableException(LlmFailureReason::Disabled);
            }

            public function interpretGoal(string $rawGoal, array $selectedSkills, array $catalogSkills): GoalInterpretationResult
            {
                throw new LlmUnavailableException(LlmFailureReason::Disabled);
            }

            public function personalizePath(LearnerContext $context, GoalContext $goal, GapReport $gap): PersonalizedPathResult
            {
                return ($this->personalize)(++$this->calls);
            }
        };
        $this->app->instance(LlmClientInterface::class, $client);

        return $client;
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

        return FakeLlmClient::steps($first, self::step($gap, 'laravel:create-endpoint'));
    }

    private static function step(GapReport $gap, string $key): PlannedStep
    {
        return new PlannedStep(
            $key,
            'Laravel',
            $key === 'laravel:list-endpoint' ? self::LLM_TITLE : 'LLM: accept a new task',
            'Create the endpoint in Laravel, reusing what you built with Django.',
            self::LLM_RATIONALE,
            25,
            'A request returns the expected JSON.',
            $gap->byKey($key)?->requirementId,
            false,
            ['Define the route in Laravel.', 'Return the tasks as JSON.', 'Request the route and check the JSON body.'],
        );
    }
}
