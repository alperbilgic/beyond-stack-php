<?php

declare(strict_types=1);

namespace Tests\Feature\Path;

use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Enums\GapStatus;
use App\Enums\PathGenerationMode;
use App\Enums\PathStatus;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearningPath;
use App\Models\LearningStep;
use App\Services\Path\RevisionFlowService;
use App\Support\CurrentLearner;
use Database\Seeders\LearnerSeeder;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class RevisionFlowServiceTest extends TestCase
{
    use RefreshDatabase;

    private const TASK_API = 'Build a Laravel API that lists tasks and accepts a new task.';

    private const AUTH_API = 'Build a Laravel API that lists tasks and accepts a new task with authentication.';

    private const AUTH = 'auth:restrict-access';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
        $this->seed(LearnerSeeder::class);
    }

    public function test_prepare_writes_nothing_and_calls_the_llm_outside_a_transaction(): void
    {
        [$goal, $path] = $this->builtPath(self::AUTH_API);
        $goal->update(['agreed_outcome' => self::TASK_API]);
        $before = $this->database($goal, $path);

        $baseline = DB::transactionLevel();
        $levels = [];
        $fake = FakeLlmClient::bind()->willPersonalize($this->sameSteps($path));
        DB::listen(function () use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });

        $prepared = $this->flow()->prepare($goal);

        $this->assertNotNull($prepared);
        $this->assertSame(1, $fake->calls('personalizePath'));
        $this->assertSame($path->id, $prepared['shown']['path']);
        $this->assertSame([$this->stepFor($path, self::AUTH)->id], $prepared['preview']->removedStepIds);
        $this->assertSame($before, $this->database($goal, $path));
        $this->assertNotSame([], $levels);
        $this->assertSame([$baseline], array_values(array_unique($levels)), 'prepare opens no transaction.');
    }

    public function test_prepare_reports_a_gap_change_the_exercises_do_not_show(): void
    {
        [$goal, $path] = $this->builtPath(self::TASK_API);
        $goal->update(['agreed_outcome' => 'Build a Laravel API that lists tasks and accepts a new task, and stores tasks in a relational database.']);

        $prepared = $this->flow()->prepare($goal);

        $this->assertNotNull($prepared);
        $this->assertTrue($prepared['preview']->isEmpty());
        $this->assertSame(['sql:task-storage'], array_map(fn ($item): string => $item->capabilityKey, $prepared['gapChanges']['added']));
        $this->assertSame(GapStatus::CarriesOver, $prepared['gapChanges']['added'][0]->status);
        $this->assertSame([], $prepared['gapChanges']['removed']);
        $this->assertSame([], $prepared['gapChanges']['changed']);

        $this->assertSame(RevisionFlowService::APPLIED, $this->flow()->apply($goal, $prepared['shown']));
        $again = $this->flow()->prepare($goal);
        $this->assertNotNull($again);
        $this->assertSame(['added' => [], 'removed' => [], 'changed' => []], $again['gapChanges']);
    }

    public function test_prepare_without_a_path_is_null(): void
    {
        $learner = $this->learner();
        $this->post(route('goals.store-description'), ['description' => self::TASK_API]);

        $this->assertNull($this->flow()->prepare($learner->goals()->sole()));
    }

    public function test_apply_stores_the_gap_and_links_new_steps(): void
    {
        [$goal, $path] = $this->builtPath(self::TASK_API);
        $goal->update(['agreed_outcome' => self::AUTH_API]);
        $prepared = $this->flow()->prepare($goal);
        $this->assertNotNull($prepared);
        $this->assertSame(0, $goal->requirements()->where('capability_key', self::AUTH)->count());

        $this->assertSame(RevisionFlowService::APPLIED, $this->flow()->apply($goal, $prepared['shown']));

        $requirement = $goal->requirements()->where('capability_key', self::AUTH)->sole();
        $this->assertSame($requirement->id, $this->stepFor($path, self::AUTH)->goal_requirement_id);

        // The same shown revision again (a double submit that raced the
        // session's applied mark) finds the path changed and writes nothing.
        $after = $this->database($goal, $path);
        $this->assertSame(RevisionFlowService::CHANGED, $this->flow()->apply($goal, $prepared['shown']));
        $this->assertSame($after, $this->database($goal, $path));
    }

    public function test_apply_changes_nothing_when_the_path_changed_since_the_preview(): void
    {
        [$goal, $path] = $this->builtPath(self::TASK_API);
        $goal->update(['agreed_outcome' => self::AUTH_API]);
        $prepared = $this->flow()->prepare($goal);
        $this->assertNotNull($prepared);

        // Another tab completes a step.
        $step = $path->steps()->where('status', StepStatus::Pending->value)->orderBy('sort_order')->firstOrFail();
        $step->update(['status' => StepStatus::Completed, 'completed_at' => now()]);
        $before = $this->database($goal, $path);

        $this->assertSame(RevisionFlowService::CHANGED, $this->flow()->apply($goal, $prepared['shown']));
        $this->assertSame($before, $this->database($goal, $path));
    }

    public function test_apply_reports_a_superseded_path(): void
    {
        [$goal, $path] = $this->builtPath(self::TASK_API);
        $prepared = $this->flow()->prepare($goal);
        $this->assertNotNull($prepared);

        LearningPath::factory()->for($goal)->create([
            'generation_mode' => PathGenerationMode::Personalized,
            'status' => PathStatus::Active,
            'total_estimated_minutes' => 0,
        ]);
        $before = $this->database($goal, $path);

        $this->assertSame(RevisionFlowService::SUPERSEDED, $this->flow()->apply($goal, $prepared['shown']));
        $this->assertSame($before, $this->database($goal, $path));
    }

    public function test_apply_never_calls_the_llm(): void
    {
        [$goal, $path] = $this->builtPath(self::TASK_API);
        $fake = FakeLlmClient::bind()->willPersonalize($this->sameSteps($path));
        $prepared = $this->flow()->prepare($goal);
        $this->assertNotNull($prepared);

        $this->assertSame(RevisionFlowService::APPLIED, $this->flow()->apply($goal, $prepared['shown']));

        $this->assertSame(1, $fake->calls('personalizePath'));
        $this->assertSame(PathGenerationMode::Personalized, $path->refresh()->generation_mode);
    }

    public function test_instructions_change_invalidates_prepared_preview(): void
    {
        [$goal, $path] = $this->builtPath(self::TASK_API);
        $goal->update(['agreed_outcome' => self::AUTH_API]);
        $prepared = $this->flow()->prepare($goal);
        $this->assertNotNull($prepared);

        // Another tab's revision rewrote only the instructions of a pending step.
        $step = $path->steps()->where('status', StepStatus::Pending->value)->orderBy('sort_order')->firstOrFail();
        $step->update(['instructions' => ['A new first action.', 'A new second action.', 'A new third action.']]);
        $before = $this->database($goal, $path);

        $this->assertSame(RevisionFlowService::CHANGED, $this->flow()->apply($goal, $prepared['shown']));
        $this->assertSame($before, $this->database($goal, $path));
        $this->assertSame(0, $goal->requirements()->where('capability_key', self::AUTH)->count());
    }

    public function test_apply_keeps_the_shown_instructions(): void
    {
        [$goal, $path] = $this->builtPath(self::TASK_API);
        $step = $path->steps()->where('status', StepStatus::Pending->value)->orderBy('sort_order')->firstOrFail();
        $instructions = ['Shown first action.', 'Shown second action.', 'Shown third action.'];
        $candidate = $this->sameSteps($path);
        $steps = array_map(
            fn (PlannedStep $s): PlannedStep => $s->outcomeKey === $step->outcome_key
                ? PlannedStep::fromArray(['instructions' => $instructions] + $s->toArray())
                : $s,
            $candidate->steps,
        );
        FakeLlmClient::bind()->willPersonalize(FakeLlmClient::steps(...$steps));
        $prepared = $this->flow()->prepare($goal);
        $this->assertNotNull($prepared);
        $this->assertSame([$step->id], array_map(fn ($r): int => $r->stepId, $prepared['preview']->revised));

        $this->assertSame(RevisionFlowService::APPLIED, $this->flow()->apply($goal, $prepared['shown']));

        $this->assertSame($instructions, LearningStep::findOrFail($step->id)->instructionList());
    }

    private function flow(): RevisionFlowService
    {
        return app(RevisionFlowService::class);
    }

    private function learner(): Learner
    {
        $learner = Learner::query()->where('slug', 'django-api-builder')->firstOrFail();
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id]);

        return $learner;
    }

    /**
     * @return array{Goal, LearningPath}
     */
    private function builtPath(string $outcome): array
    {
        $learner = $this->learner();
        $this->post(route('goals.store-description'), ['description' => $outcome]);
        $goal = $learner->goals()->sole();
        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));

        return [$goal->refresh(), $goal->paths()->sole()];
    }

    /**
     * The stored steps as a personalized candidate.
     */
    private function sameSteps(LearningPath $path): PersonalizedPathResult
    {
        $steps = array_map(
            fn (LearningStep $s): PlannedStep => new PlannedStep($s->outcome_key, $s->skill_label, $s->title, $s->exercise, $s->rationale, $s->estimated_minutes, $s->completion_criterion, $s->goal_requirement_id, (bool) $s->is_optional, $s->instructionList()),
            $path->steps()->orderBy('sort_order')->get()->all(),
        );

        return FakeLlmClient::steps(...array_values($steps));
    }

    private function stepFor(LearningPath $path, string $key): LearningStep
    {
        return $path->steps()->where('outcome_key', $key)->sole();
    }

    /**
     * @return array{requirements: list<array<string, mixed>>, steps: list<array<string, mixed>>, path: array<string, mixed>}
     */
    private function database(Goal $goal, LearningPath $path): array
    {
        return [
            'requirements' => array_values($goal->requirements()->orderBy('id')->get()->map(fn (GoalRequirement $r): array => $r->attributesToArray())->all()),
            'steps' => array_values($path->steps()->orderBy('id')->get()->map(fn (LearningStep $s): array => $s->attributesToArray())->all()),
            'path' => LearningPath::query()->findOrFail($path->id)->attributesToArray(),
        ];
    }
}
