<?php

declare(strict_types=1);

namespace Tests\Feature\Path;

use App\Data\PathRevisionPreview;
use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Data\RevisedStep;
use App\Enums\GoalStatus;
use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;
use App\Enums\PathStatus;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\LearningPath;
use App\Models\LearningStep;
use App\Services\Path\PathRevisionService;
use Database\Seeders\SkillCatalogSeeder;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use PDO;
use PDOException;
use Tests\TestCase;

class PathRevisionServiceTest extends TestCase
{
    use RefreshDatabase;

    private const LIST = 'laravel:list-endpoint';

    private const CREATE = 'laravel:create-endpoint';

    private const AUTH = 'auth:restrict-access';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_adding_auth_keeps_completed_list_endpoint(): void
    {
        $path = $this->path(PathGenerationMode::Personalized);
        $list = $this->step($path, $this->planned(self::LIST), 1, completed: true);
        $create = $this->step($path, $this->planned(self::CREATE), 2);
        $completedAt = $list->completed_at?->toDateTimeString();

        $candidate = $this->candidate([$this->planned(self::LIST), $this->planned(self::CREATE), $this->planned(self::AUTH)]);
        $preview = $this->service()->preview($path, $candidate);

        $this->assertSame($path->id, $preview->learningPathId);
        $this->assertSame([$list->id], $preview->retainedCompletedStepIds);
        $this->assertSame([self::AUTH], array_map(fn (PlannedStep $s): string => $s->outcomeKey, $preview->added));
        $this->assertSame([], $preview->removedStepIds);
        $this->assertSame([], $preview->revised);
        $this->assertFalse($preview->isEmpty());

        $applied = $this->service()->apply($path, $preview);

        $steps = $applied->steps()->get();
        $this->assertSame([self::LIST, self::CREATE, self::AUTH], $steps->pluck('outcome_key')->all());
        $this->assertSame([1, 2, 3], $steps->pluck('sort_order')->all());
        $this->assertSame($list->id, $steps[0]->id);
        $this->assertSame(StepStatus::Completed, $steps[0]->status);
        $this->assertSame($completedAt, $steps[0]->completed_at?->toDateTimeString());
        $this->assertSame($create->id, $steps[1]->id);
        $this->assertSame(StepStatus::Pending, $steps[2]->status);
        $this->assertNull($steps[2]->completed_at);
        $this->assertSame('Restrict the task endpoints', $steps[2]->title);
    }

    public function test_changed_pending_step_is_revised(): void
    {
        $path = $this->path(PathGenerationMode::Personalized);
        $this->step($path, $this->planned(self::LIST), 1, completed: true);
        $create = $this->step($path, $this->planned(self::CREATE), 2);

        $changed = $this->planned(self::CREATE, exercise: 'Add POST /tasks with validation and a 201 response.');
        $preview = $this->service()->preview($path, $this->candidate([$this->planned(self::LIST), $changed]));

        $this->assertCount(1, $preview->revised);
        $this->assertSame($create->id, $preview->revised[0]->stepId);
        $this->assertEquals($changed, $preview->revised[0]->replacement);
        $this->assertSame([], $preview->added);
        $this->assertSame([], $preview->removedStepIds);

        $this->service()->apply($path, $preview);

        $fresh = LearningStep::findOrFail($create->id);
        $this->assertSame('Add POST /tasks with validation and a 201 response.', $fresh->exercise);
        $this->assertSame(StepStatus::Pending, $fresh->status);
        $this->assertSame(2, $fresh->sort_order);
        $this->assertSame(2, $path->steps()->count());
    }

    public function test_instructions_only_change_is_revised(): void
    {
        $path = $this->path(PathGenerationMode::Personalized);
        $this->step($path, $this->planned(self::LIST), 1, completed: true);
        $create = $this->step($path, $this->planned(self::CREATE), 2);
        $instructions = ['Add a store method.', 'Validate the title.', 'Return the task with 201.', 'Send a request without a title.'];

        $changed = $this->planned(self::CREATE, instructions: $instructions);
        $preview = $this->service()->preview($path, $this->candidate([$this->planned(self::LIST), $changed]));

        $this->assertCount(1, $preview->revised);
        $this->assertSame($create->id, $preview->revised[0]->stepId);
        $this->assertSame($instructions, $preview->revised[0]->replacement->instructions);
        $this->assertSame([], $preview->added);
        $this->assertSame([], $preview->removedStepIds);
        $this->assertFalse($preview->isEmpty());

        $this->service()->apply($path, $preview);

        $fresh = LearningStep::findOrFail($create->id);
        $this->assertSame($instructions, $fresh->instructionList());
        $this->assertSame($this->planned(self::CREATE)->exercise, $fresh->exercise);
        $this->assertSame(StepStatus::Pending, $fresh->status);
        $this->assertTrue($this->service()->preview($path, $this->candidate([$this->planned(self::LIST), $changed]))->isEmpty());
    }

    public function test_null_and_empty_instructions_are_equal(): void
    {
        $path = $this->path(PathGenerationMode::Personalized);
        $list = $this->step($path, $this->planned(self::LIST, instructions: []), 1);
        $create = $this->step($path, $this->planned(self::CREATE, instructions: []), 2);
        DB::table('learning_steps')->where('id', $list->id)->update(['instructions' => null]);
        $this->assertNull(DB::table('learning_steps')->where('id', $list->id)->value('instructions'));

        $candidate = $this->candidate([$this->planned(self::LIST, instructions: []), $this->planned(self::CREATE, instructions: [])]);
        $preview = $this->service()->preview($path, $candidate);

        $this->assertSame([], $preview->revised);
        $this->assertTrue($preview->isEmpty());

        // Blank stored entries normalize away too.
        LearningStep::findOrFail($create->id)->update(['instructions' => ['  ', '']]);
        $this->assertTrue($this->service()->preview($path, $candidate)->isEmpty());
    }

    public function test_completed_step_keeps_exercise_and_instructions(): void
    {
        $path = $this->path(PathGenerationMode::Personalized);
        $stored = ['Define the route.', 'Return two tasks.', 'Check the JSON.'];
        $list = $this->step($path, $this->planned(self::LIST, instructions: $stored), 1, completed: true);
        $completedAt = $list->completed_at?->toDateTimeString();

        $candidate = $this->candidate([
            $this->planned(self::LIST, exercise: 'New wording.', instructions: ['New first.', 'New second.', 'New third.']),
            $this->planned(self::CREATE),
        ]);
        $preview = $this->service()->preview($path, $candidate);

        $this->assertSame([$list->id], $preview->retainedCompletedStepIds);
        $this->assertSame([], $preview->revised);

        $this->service()->apply($path, $preview);

        $fresh = LearningStep::findOrFail($list->id);
        $this->assertSame(StepStatus::Completed, $fresh->status);
        $this->assertSame($completedAt, $fresh->completed_at?->toDateTimeString());
        $this->assertSame($this->planned(self::LIST)->exercise, $fresh->exercise);
        $this->assertSame($stored, $fresh->instructionList());
        $this->assertSame([self::LIST, self::CREATE], $path->steps()->pluck('outcome_key')->all());
    }

    public function test_completed_step_is_retained_not_revised_when_its_text_changes(): void
    {
        $path = $this->path(PathGenerationMode::Personalized);
        $list = $this->step($path, $this->planned(self::LIST), 1, completed: true);

        $preview = $this->service()->preview($path, $this->candidate([$this->planned(self::LIST, exercise: 'New wording.')]));

        $this->assertSame([$list->id], $preview->retainedCompletedStepIds);
        $this->assertSame([], $preview->revised);
        $this->assertTrue($preview->isEmpty());
    }

    public function test_pending_step_absent_from_candidate_is_removed(): void
    {
        $path = $this->path(PathGenerationMode::Personalized);
        $list = $this->step($path, $this->planned(self::LIST), 1);
        $create = $this->step($path, $this->planned(self::CREATE), 2);

        $preview = $this->service()->preview($path, $this->candidate([$this->planned(self::LIST)]));

        $this->assertSame([$create->id], $preview->removedStepIds);
        $this->assertSame([], $preview->added);
        $this->assertSame([], $preview->revised);
        $this->assertSame([], $preview->retainedCompletedStepIds);

        $this->service()->apply($path, $preview);

        $this->assertNull(LearningStep::find($create->id));
        $this->assertSame([$list->id], $path->steps()->pluck('id')->all());
    }

    public function test_completed_step_with_dropped_outcome_is_listed_removed_but_kept_completed(): void
    {
        $path = $this->path(PathGenerationMode::Personalized);
        $list = $this->step($path, $this->planned(self::LIST), 1, completed: true);
        $auth = $this->step($path, $this->planned(self::AUTH), 2, completed: true);
        $create = $this->step($path, $this->planned(self::CREATE), 3);
        $completedAt = $auth->completed_at?->toDateTimeString();

        $preview = $this->service()->preview($path, $this->candidate([$this->planned(self::LIST), $this->planned(self::CREATE)]));

        $this->assertSame([$auth->id], $preview->removedStepIds);
        $this->assertSame([$list->id], $preview->retainedCompletedStepIds);

        $this->service()->apply($path, $preview);

        $steps = $path->steps()->get();
        $this->assertSame([$list->id, $create->id, $auth->id], $steps->pluck('id')->all());
        $this->assertSame([1, 2], $steps->take(2)->pluck('sort_order')->all());
        $kept = $steps[2];
        $this->assertGreaterThanOrEqual(PathRevisionService::HISTORY_SORT_BASE, $kept->sort_order);
        $this->assertSame(StepStatus::Completed, $kept->status);
        $this->assertSame($completedAt, $kept->completed_at?->toDateTimeString());
        $this->assertSame(self::AUTH, $kept->outcome_key);
        $this->assertSame($this->planned(self::AUTH)->rationale, $kept->rationale);
        $this->assertTrue(PathRevisionService::isNoLongerPartOfGoal($kept));
        $this->assertFalse(PathRevisionService::isNoLongerPartOfGoal($steps[0]));

        // The history entry is not offered as a removal again.
        $again = $this->service()->preview($path->fresh() ?? $path, $this->candidate([$this->planned(self::LIST), $this->planned(self::CREATE)]));
        $this->assertTrue($again->isEmpty());
        $this->assertSame([], $again->removedStepIds);
    }

    public function test_dropped_outcome_that_returns_regains_its_credit(): void
    {
        $path = $this->path(PathGenerationMode::Personalized);
        $this->step($path, $this->planned(self::LIST), 1, completed: true);
        $auth = $this->step($path, $this->planned(self::AUTH), 2, completed: true);
        $service = $this->service();
        $service->apply($path, $service->preview($path, $this->candidate([$this->planned(self::LIST)])));

        $preview = $service->preview($path, $this->candidate([$this->planned(self::AUTH), $this->planned(self::LIST)]));

        $this->assertSame([], $preview->added);
        $this->assertContains($auth->id, $preview->retainedCompletedStepIds);
        $this->assertContains($auth->id, array_map(fn (RevisedStep $r): int => $r->stepId, $preview->revised));
        $this->assertFalse($preview->isEmpty());

        $service->apply($path, $preview);

        $fresh = LearningStep::findOrFail($auth->id);
        $this->assertSame(1, $fresh->sort_order);
        $this->assertSame(StepStatus::Completed, $fresh->status);
        $this->assertFalse(PathRevisionService::isNoLongerPartOfGoal($fresh));
        $this->assertSame($this->planned(self::AUTH)->rationale, $fresh->rationale);
    }

    public function test_basic_to_personalized_retains_completion(): void
    {
        $path = $this->path(PathGenerationMode::BasicFallback, LlmFailureReason::ForcedOutage);
        $list = $this->step($path, $this->planned(self::LIST, title: 'Port a list endpoint you have written before'), 1, completed: true);
        $create = $this->step($path, $this->planned(self::CREATE), 2);

        $candidate = $this->candidate([
            $this->planned(self::LIST, title: 'LLM: port your Django list view'),
            $this->planned(self::CREATE, title: 'LLM: accept a new task'),
        ], PathGenerationMode::Personalized);
        $preview = $this->service()->preview($path, $candidate);

        $this->assertSame([$list->id], $preview->retainedCompletedStepIds);
        $this->assertSame([$create->id], array_map(fn ($r): int => $r->stepId, $preview->revised));

        $applied = $this->service()->apply($path, $preview);

        $this->assertSame(PathGenerationMode::Personalized, $applied->generation_mode);
        $this->assertNull($applied->fallback_reason);
        $fresh = LearningStep::findOrFail($list->id);
        $this->assertSame(StepStatus::Completed, $fresh->status);
        $this->assertNotNull($fresh->completed_at);
        $this->assertSame('Port a list endpoint you have written before', $fresh->title);
        $this->assertSame('LLM: accept a new task', LearningStep::findOrFail($create->id)->title);

        $reloaded = LearningPath::findOrFail($path->id);
        $this->assertSame(PathGenerationMode::Personalized, $reloaded->generation_mode);
        $this->assertNull($reloaded->fallback_reason);
    }

    public function test_apply_is_idempotent_and_recomputes_total_and_status(): void
    {
        $path = $this->path(PathGenerationMode::Personalized, status: PathStatus::Completed, total: 40);
        $path->goal()->update(['status' => GoalStatus::Completed]);
        $this->step($path, $this->planned(self::LIST, minutes: 20), 1, completed: true);
        $this->step($path, $this->planned(self::CREATE, minutes: 20), 2, completed: true);

        $candidate = $this->candidate([
            $this->planned(self::LIST, minutes: 20),
            $this->planned(self::CREATE, minutes: 20),
            $this->planned(self::AUTH, minutes: 35),
        ]);
        $preview = $this->service()->preview($path, $candidate);

        $first = $this->service()->apply($path, $preview);

        $this->assertSame(75, $first->total_estimated_minutes);
        $this->assertSame(PathStatus::Active, $first->status);
        $this->assertSame(GoalStatus::Active, Goal::findOrFail($path->goal_id)->status);
        $snapshot = $this->snapshot($path);

        $second = $this->service()->apply($path, $preview);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(75, $second->total_estimated_minutes);
        $this->assertSame(PathStatus::Active, $second->status);
        $this->assertSame($snapshot, $this->snapshot($path));
        $this->assertTrue($this->service()->preview($path, $candidate)->isEmpty());
    }

    public function test_apply_completes_path_when_no_required_step_is_pending(): void
    {
        $path = $this->path(PathGenerationMode::Personalized, total: 40);
        $path->goal()->update(['status' => GoalStatus::Active]);
        $this->step($path, $this->planned(self::LIST), 1, completed: true);
        $this->step($path, $this->planned(self::CREATE), 2);

        $applied = $this->service()->apply($path, $this->service()->preview($path, $this->candidate([$this->planned(self::LIST)])));

        $this->assertSame(PathStatus::Completed, $applied->status);
        $this->assertSame(20, $applied->total_estimated_minutes);
        $this->assertSame(GoalStatus::Completed, Goal::findOrFail($path->goal_id)->status);
    }

    public function test_empty_preview_when_nothing_changes(): void
    {
        $path = $this->path(PathGenerationMode::Personalized);
        $list = $this->step($path, $this->planned(self::LIST), 1, completed: true);
        $this->step($path, $this->planned(self::CREATE), 2);

        $preview = $this->service()->preview($path, $this->candidate([$this->planned(self::LIST), $this->planned(self::CREATE)]));

        $this->assertTrue($preview->isEmpty());
        $this->assertSame([], $preview->added);
        $this->assertSame([], $preview->removedStepIds);
        $this->assertSame([], $preview->revised);
        $this->assertSame([$list->id], $preview->retainedCompletedStepIds);
    }

    public function test_apply_rejects_a_preview_of_another_path(): void
    {
        $path = $this->path(PathGenerationMode::Personalized);
        $other = $this->path(PathGenerationMode::Personalized);
        $preview = $this->service()->preview($other, $this->candidate([$this->planned(self::LIST)]));

        $this->expectException(InvalidArgumentException::class);

        $this->service()->apply($path, $preview);
    }

    public function test_apply_rejects_a_superseded_path(): void
    {
        $path = $this->path(PathGenerationMode::Personalized, status: PathStatus::Completed, total: 20);
        $path->goal()->update(['status' => GoalStatus::Completed]);
        $this->step($path, $this->planned(self::LIST), 1, completed: true);
        $preview = $this->service()->preview($path, $this->candidate([$this->planned(self::LIST), $this->planned(self::AUTH)]));

        $newer = $this->path(PathGenerationMode::Personalized);
        $newer->update(['goal_id' => $path->goal_id]);
        Goal::query()->whereKey($path->goal_id)->update(['status' => GoalStatus::Active]);
        $this->step($newer, $this->planned(self::CREATE), 1);

        try {
            $this->service()->apply($path, $preview);
            $this->fail('A superseded path was revised.');
        } catch (DomainException) {
        }

        $this->assertSame(PathStatus::Completed, LearningPath::findOrFail($path->id)->status);
        $this->assertSame(1, LearningPath::where('goal_id', $path->goal_id)->where('status', PathStatus::Active)->count());
        $this->assertSame(1, $path->steps()->count());
        $this->assertSame(GoalStatus::Active, Goal::findOrFail($path->goal_id)->status);
    }

    public function test_reordered_pending_steps_are_previewed_as_revised(): void
    {
        $path = $this->path(PathGenerationMode::Personalized);
        $list = $this->step($path, $this->planned(self::LIST), 1, completed: true);
        $create = $this->step($path, $this->planned(self::CREATE), 2);
        $auth = $this->step($path, $this->planned(self::AUTH), 3);

        $candidate = $this->candidate([$this->planned(self::LIST), $this->planned(self::AUTH), $this->planned(self::CREATE)]);
        $preview = $this->service()->preview($path, $candidate);

        $this->assertFalse($preview->isEmpty());
        $this->assertEqualsCanonicalizing([$auth->id, $create->id], array_map(fn (RevisedStep $r): int => $r->stepId, $preview->revised));
        $this->assertSame([$list->id], $preview->retainedCompletedStepIds);

        $this->service()->apply($path, $preview);

        $this->assertSame([$list->id, $auth->id, $create->id], $path->steps()->pluck('id')->all());
        $this->assertSame(StepStatus::Completed, LearningStep::findOrFail($list->id)->status);
        $this->assertTrue($this->service()->preview($path, $candidate)->isEmpty());
    }

    public function test_reordered_completed_steps_are_previewed_and_keep_credit(): void
    {
        $path = $this->path(PathGenerationMode::Personalized);
        $list = $this->step($path, $this->planned(self::LIST), 1, completed: true);
        $create = $this->step($path, $this->planned(self::CREATE), 2, completed: true);
        $this->step($path, $this->planned(self::AUTH), 3);

        $candidate = $this->candidate([$this->planned(self::CREATE), $this->planned(self::LIST), $this->planned(self::AUTH)]);
        $preview = $this->service()->preview($path, $candidate);

        $this->assertFalse($preview->isEmpty());
        $this->assertSame([$create->id, $list->id], $preview->retainedCompletedStepIds);
        $this->assertEqualsCanonicalizing([$create->id, $list->id], array_map(fn (RevisedStep $r): int => $r->stepId, $preview->revised));
        foreach ($preview->revised as $revised) {
            $this->assertSame($this->planned($revised->replacement->outcomeKey)->title, $revised->replacement->title);
        }

        $this->service()->apply($path, $preview);

        $this->assertSame([$create->id, $list->id], $path->steps()->take(2)->pluck('id')->all());
        $this->assertSame(2, $path->steps()->where('status', StepStatus::Completed)->count());
        $this->assertTrue($this->service()->preview($path, $candidate)->isEmpty());
    }

    public function test_generated_rationale_starting_with_the_history_label_is_ordinary_text(): void
    {
        $rationale = 'No longer part of this goal. Your old route handlers are replaced by Laravel controllers.';
        $path = $this->path(PathGenerationMode::Personalized);
        $list = $this->step($path, $this->planned(self::LIST, rationale: $rationale), 1, completed: true);
        $auth = $this->step($path, $this->planned(self::AUTH, rationale: $rationale), 2, completed: true);
        $this->step($path, $this->planned(self::CREATE), 3);

        $this->assertFalse(PathRevisionService::isNoLongerPartOfGoal($list));
        $preview = $this->service()->preview($path, $this->candidate([$this->planned(self::LIST, rationale: $rationale), $this->planned(self::CREATE)]));

        $this->assertSame([$auth->id], $preview->removedStepIds);
        $this->assertSame([], $preview->revised);

        $this->service()->apply($path, $preview);

        $this->assertSame($rationale, LearningStep::findOrFail($list->id)->rationale);
        $this->assertSame($rationale, LearningStep::findOrFail($auth->id)->rationale);
        $this->assertFalse(PathRevisionService::isNoLongerPartOfGoal(LearningStep::findOrFail($list->id)));
        $this->assertTrue(PathRevisionService::isNoLongerPartOfGoal(LearningStep::findOrFail($auth->id)));
    }

    /**
     * A reader holds its lock while apply commits, then lets go during the
     * first back-off: the blocked SQLite transaction is rolled back and the
     * retry commits.
     */
    public function test_apply_recovers_when_its_commit_is_blocked_by_a_reader(): void
    {
        $this->onSharedDatabaseFile(function (PDO $other, string $connection): void {
            [$path, $preview] = $this->listThenAuth();
            $other->exec('BEGIN DEFERRED TRANSACTION');
            $this->assertSame(1, (int) $other->query("SELECT count(*) FROM learning_steps WHERE learning_path_id = {$path->id}")?->fetchColumn());
            $released = $this->onFirstBackOff(fn () => $other->exec('ROLLBACK'));

            $this->service()->apply($path, $preview);

            $this->assertTrue($released->value, 'The commit was never blocked.');
            $this->assertNoOpenTransaction($connection);
            $this->assertSame(2, (int) $other->query("SELECT count(*) FROM learning_steps WHERE learning_path_id = {$path->id}")?->fetchColumn());
        });
    }

    /**
     * A reader holds its lock through every try. The error reaches the
     * caller, and no SQLite transaction is left open on the connection.
     */
    public function test_apply_leaves_no_open_transaction_when_every_commit_is_blocked(): void
    {
        $this->onSharedDatabaseFile(function (PDO $other, string $connection): void {
            [$path, $preview] = $this->listThenAuth();
            $other->exec('BEGIN DEFERRED TRANSACTION');
            $this->assertSame(1, (int) $other->query("SELECT count(*) FROM learning_steps WHERE learning_path_id = {$path->id}")?->fetchColumn());
            Sleep::fake();

            try {
                $this->service()->apply($path, $preview);
                $this->fail('A blocked commit was reported as applied.');
            } catch (QueryException|PDOException $e) {
                $this->assertStringContainsString('locked', $e->getMessage());
            }

            $this->assertNoOpenTransaction($connection);
            $other->exec('ROLLBACK');
            $this->assertSame(1, (int) $other->query("SELECT count(*) FROM learning_steps WHERE learning_path_id = {$path->id}")?->fetchColumn());
            $this->assertSame(1, LearningStep::where('learning_path_id', $path->id)->count());
        });
    }

    /**
     * @return array{LearningPath, PathRevisionPreview}
     */
    private function listThenAuth(): array
    {
        $path = $this->path(PathGenerationMode::Personalized);
        $this->step($path, $this->planned(self::LIST), 1, completed: true);

        return [$path, $this->service()->preview($path, $this->candidate([$this->planned(self::LIST), $this->planned(self::AUTH)]))];
    }

    /**
     * Runs the test on a temporary database file that the default
     * connection and a second, raw PDO connection share. A short busy
     * timeout lets a blocked commit fail fast.
     *
     * @param  callable(PDO, string): void  $test
     */
    private function onSharedDatabaseFile(callable $test): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'path-revision-');
        $default = DB::getDefaultConnection();
        config(['database.connections.path_revision' => array_merge(
            (array) config('database.connections.sqlite'),
            ['database' => $file, 'busy_timeout' => 100],
        )]);
        DB::setDefaultConnection('path_revision');
        $other = null;

        try {
            $this->artisan('migrate', ['--database' => 'path_revision'])->assertSuccessful();
            $this->seed(SkillCatalogSeeder::class);
            $other = new PDO('sqlite:'.$file);
            $other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $other->setAttribute(PDO::ATTR_TIMEOUT, 1);

            $test($other, 'path_revision');
        } finally {
            $other = null;
            DB::purge('path_revision');
            DB::setDefaultConnection($default);
            @unlink($file);
        }
    }

    /**
     * Fakes the back-off sleep and runs the other connection's move during
     * the first one.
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

    private function service(): PathRevisionService
    {
        return app(PathRevisionService::class);
    }

    private function path(PathGenerationMode $mode, ?LlmFailureReason $reason = null, PathStatus $status = PathStatus::Active, int $total = 0): LearningPath
    {
        return LearningPath::factory()->create([
            'generation_mode' => $mode,
            'fallback_reason' => $reason?->value,
            'status' => $status,
            'total_estimated_minutes' => $total,
        ]);
    }

    private function step(LearningPath $path, PlannedStep $planned, int $sortOrder, bool $completed = false): LearningStep
    {
        return LearningStep::factory()->create([
            'learning_path_id' => $path->id,
            'goal_requirement_id' => $planned->goalRequirementId,
            'outcome_key' => $planned->outcomeKey,
            'skill_label' => $planned->skillLabel,
            'title' => $planned->title,
            'exercise' => $planned->exercise,
            'rationale' => $planned->rationale,
            'estimated_minutes' => $planned->estimatedMinutes,
            'completion_criterion' => $planned->completionCriterion,
            'status' => $completed ? StepStatus::Completed : StepStatus::Pending,
            'sort_order' => $sortOrder,
            'completed_at' => $completed ? Carbon::parse('2026-12-01 10:00:00') : null,
            'is_optional' => $planned->isOptional,
            'instructions' => $planned->instructions,
        ]);
    }

    /**
     * @param  list<string>|null  $instructions  null gives the key's default list
     */
    private function planned(string $key, ?string $title = null, ?string $exercise = null, int $minutes = 20, ?string $rationale = null, ?array $instructions = null): PlannedStep
    {
        $texts = [
            self::LIST => ['Build a list endpoint', 'Create GET /tasks in Laravel.', 'A request returns two example tasks as JSON.'],
            self::CREATE => ['Accept a new task', 'Create POST /tasks that validates input and returns 201.', 'A valid POST returns 201 and an invalid one 422.'],
            self::AUTH => ['Restrict the task endpoints', 'Restrict the task endpoints to authenticated requests.', 'An unauthenticated request returns 401.'],
        ][$key];

        return new PlannedStep(
            $key,
            'Laravel',
            $title ?? $texts[0],
            $exercise ?? $texts[1],
            $rationale ?? 'Your goal needs '.$key.'.',
            $minutes,
            $texts[2],
            null,
            false,
            $instructions ?? ["Open the {$key} exercise.", 'Build the piece it describes.', 'Check the completion criterion.'],
        );
    }

    /**
     * @param  list<PlannedStep>  $steps
     */
    private function candidate(array $steps, PathGenerationMode $mode = PathGenerationMode::Personalized): PersonalizedPathResult
    {
        return new PersonalizedPathResult($steps, $mode, null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function snapshot(LearningPath $path): array
    {
        return array_values($path->steps()->get()
            ->map(fn (LearningStep $s): array => array_intersect_key($s->attributesToArray(), array_flip([
                'id', 'outcome_key', 'title', 'exercise', 'rationale', 'status', 'sort_order', 'completed_at', 'updated_at',
            ])))
            ->all());
    }
}
