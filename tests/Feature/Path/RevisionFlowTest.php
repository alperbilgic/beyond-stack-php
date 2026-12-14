<?php

declare(strict_types=1);

namespace Tests\Feature\Path;

use App\Data\CvExtractionResult;
use App\Data\GapReport;
use App\Data\GoalContext;
use App\Data\GoalInterpretationResult;
use App\Data\LearnerContext;
use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Enums\GoalStatus;
use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;
use App\Enums\PathStatus;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearningPath;
use App\Models\LearningStep;
use App\Models\Skill;
use App\Services\Llm\LlmClientInterface;
use App\Services\Llm\LlmUnavailableException;
use App\Services\Path\PathRevisionService;
use App\Services\Path\ProgressService;
use App\Support\CurrentLearner;
use Database\Seeders\LearnerSeeder;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class RevisionFlowTest extends TestCase
{
    use RefreshDatabase;

    private const TASK_API = 'Build a Laravel API that lists tasks and accepts a new task.';

    private const AUTH_API = 'Build a Laravel API that lists tasks and accepts a new task with authentication.';

    private const LIST = 'laravel:list-endpoint';

    private const CREATE = 'laravel:create-endpoint';

    private const AUTH = 'auth:restrict-access';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_goal_change_previews_before_applying(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $before = $this->snapshot($path);

        $this->get(route('goals.edit', $goal))
            ->assertOk()
            ->assertSee('action="'.route('goals.update', $goal).'"', false)
            ->assertSee(self::TASK_API);

        $this->put(route('goals.update', $goal), ['outcome' => self::AUTH_API])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'goal']));

        $list = $this->stepFor($path, self::LIST);
        $html = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))
            ->assertOk()
            ->assertSee('Preview your goal change')
            ->assertSee('action="'.route('revision.apply', $goal).'"', false)
            ->getContent();

        $added = $this->section($html, 'diff-added');
        $this->assertStringContainsString('Restrict', $added);
        $retained = $this->section($html, 'diff-retained');
        $this->assertStringContainsString(e($list->title), $retained);

        // Nothing in the path changed yet.
        $this->assertSame($before, $this->snapshot($path));
        $this->assertSame(0, $path->steps()->where('outcome_key', self::AUTH)->count());
        $this->assertSame(1, $goal->paths()->count());
    }

    public function test_apply_revision_redirects_to_path(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $list = $this->stepFor($path, self::LIST);
        $completedAt = $list->completed_at?->toDateTimeString();

        $this->put(route('goals.update', $goal), ['outcome' => self::AUTH_API]);
        $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))->assertOk();

        $this->post(route('revision.apply', $goal))->assertRedirect(route('path.show', $goal));

        $list->refresh();
        $this->assertSame(StepStatus::Completed, $list->status);
        $this->assertSame($completedAt, $list->completed_at?->toDateTimeString());
        $auth = $path->steps()->where('outcome_key', self::AUTH)->sole();
        $this->assertSame(StepStatus::Pending, $auth->status);
        $this->assertSame(1, $goal->paths()->count());

        $this->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee($list->title)
            ->assertSee($auth->title);
    }

    public function test_gap_change_on_active_goal_goes_through_preview(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $before = $this->snapshot($path);
        $this->assertSame(GoalStatus::Active, $goal->refresh()->status);

        $this->post(route('gap.targets.store', $goal), ['skill_id' => $this->skill('Automation Testing')->id])
            ->assertRedirect(route('gap.show', $goal));

        $this->post(route('path.build', $goal))
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'gap']));

        $this->assertSame(1, $goal->paths()->count());
        $this->assertSame($before, $this->snapshot($path));

        $html = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'gap']))
            ->assertOk()
            ->assertSee('Preview your skill gap change')
            ->getContent();
        $this->assertStringContainsString('Automation Testing', $this->section($html, 'diff-added'));

        $this->post(route('revision.apply', $goal))->assertRedirect(route('path.show', $goal));
        $this->assertSame(1, $path->steps()->where('outcome_key', 'testing:feature-tests')->count());
        $this->assertSame(1, $goal->paths()->count());
    }

    public function test_empty_preview_says_no_changes(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();

        $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))
            ->assertOk()
            ->assertSee('No changes')
            ->assertDontSee('action="'.route('revision.apply', $goal).'"', false)
            ->assertDontSee('class="diff-added', false)
            ->assertDontSee('class="diff-removed', false)
            ->assertDontSee('class="diff-revised', false);

        $this->assertSame(PathGenerationMode::BasicFallback, $path->refresh()->generation_mode);
    }

    public function test_unknown_source_only_changes_the_heading(): void
    {
        [$goal] = $this->builtPathWithListCompleted();

        $this->get(route('revision.preview', ['goal' => $goal, 'source' => '<script>']))
            ->assertOk()
            ->assertSee('Preview path changes')
            ->assertDontSee('<script>', false);
    }

    public function test_retry_personalization_previews_personalized_candidate(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $list = $this->stepFor($path, self::LIST);
        $before = $this->snapshot($path);

        $this->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee('Basic path (LLM unavailable)')
            ->assertSee('action="'.route('path.retry', $goal).'"', false);

        $fake = FakeLlmClient::bind()->willPersonalize($this->personalized($path));

        $this->post(route('path.retry', $goal))
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'retry']));
        $this->assertSame(0, $fake->calls('personalizePath'), 'Retry only redirects; the preview calls the LLM.');

        $html = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))
            ->assertOk()
            ->assertSee('Preview personalization')
            ->assertSee('Basic path (LLM unavailable)')
            ->assertSee('Personalized path')
            ->assertSee('action="'.route('revision.apply', $goal).'"', false)
            ->getContent();
        $create = $this->stepFor($path, self::CREATE);
        $this->assertStringContainsString(e('Personalized: '.$create->title), $this->section($html, 'diff-revised'));
        $this->assertStringContainsString(e($list->title), $this->section($html, 'diff-retained'));

        $this->assertSame($before, $this->snapshot($path));
        $this->assertSame(PathGenerationMode::BasicFallback, $path->refresh()->generation_mode);

        $this->post(route('revision.apply', $goal))->assertRedirect(route('path.show', $goal));

        $path->refresh();
        $this->assertSame(PathGenerationMode::Personalized, $path->generation_mode);
        $this->assertNull($path->fallback_reason);
        $this->assertSame(StepStatus::Completed, $list->refresh()->status);
        $this->assertSame(1, $fake->calls('personalizePath'), 'Apply reuses the candidate the learner saw.');
    }

    public function test_mode_only_retry_keeps_apply_available(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $same = array_map(
            fn (LearningStep $s): PlannedStep => new PlannedStep($s->outcome_key, $s->skill_label, $s->title, $s->exercise, $s->rationale, $s->estimated_minutes, $s->completion_criterion, $s->goal_requirement_id, (bool) $s->is_optional),
            $path->steps()->get()->all(),
        );
        FakeLlmClient::bind()->willPersonalize(new PersonalizedPathResult(array_values($same), PathGenerationMode::Personalized, null));

        $this->post(route('path.retry', $goal));
        $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))
            ->assertOk()
            ->assertSee('Basic path (LLM unavailable)')
            ->assertSee('Personalized path')
            ->assertDontSee('No changes')
            ->assertSee('action="'.route('revision.apply', $goal).'"', false);

        $this->post(route('revision.apply', $goal))->assertRedirect(route('path.show', $goal));
        $this->assertSame(PathGenerationMode::Personalized, $path->refresh()->generation_mode);
    }

    public function test_retry_while_the_llm_is_still_unavailable_keeps_the_basic_path(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();

        $this->post(route('path.retry', $goal))
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'retry']));
        $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))
            ->assertOk()
            ->assertSee('The LLM is still unavailable')
            ->assertSee('No changes');

        $this->assertSame(PathGenerationMode::BasicFallback, $path->refresh()->generation_mode);
    }

    public function test_stale_preview_is_recomputed_on_apply(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();

        // The learner previews adding authentication...
        $this->put(route('goals.update', $goal), ['outcome' => self::AUTH_API]);
        $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))->assertOk();

        // ...then, in another tab, takes authentication out again.
        $this->put(route('goals.update', $goal), ['outcome' => self::TASK_API]);

        // Form data naming steps or a candidate is ignored.
        $this->post(route('revision.apply', $goal), [
            'candidate' => ['steps' => [['outcomeKey' => self::AUTH]]],
            'added' => [self::AUTH],
            'removedStepIds' => [$this->stepFor($path, self::LIST)->id],
        ])->assertRedirect(route('path.show', $goal));

        $this->assertSame(0, $path->steps()->where('outcome_key', self::AUTH)->count());
        $this->assertSame(StepStatus::Completed, $this->stepFor($path, self::LIST)->status);

        // A no-change preview followed by a goal change applies the current goal.
        $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))->assertSee('No changes');
        $goal->refresh()->update(['agreed_outcome' => self::AUTH_API]);

        $this->post(route('revision.apply', $goal))->assertRedirect(route('path.show', $goal));
        $this->assertSame(1, $path->steps()->where('outcome_key', self::AUTH)->count());
    }

    public function test_gap_changed_while_the_candidate_was_generated_is_not_applied(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $before = $this->snapshot($path);
        $goal->refresh()->update(['agreed_outcome' => self::AUTH_API]);

        // Another request changes the goal while the LLM works on this one.
        app()->instance(LlmClientInterface::class, $this->llmThatChangesTheGoal($goal, self::TASK_API.' Store tasks in SQL.'));

        $this->post(route('revision.apply', $goal), ['source' => 'goal'])
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))
            ->assertSessionHas('status');

        $this->assertSame($before, $this->snapshot($path));
    }

    public function test_superseded_path_redirects_to_the_current_path(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $before = $this->snapshot($path);
        $goal->refresh()->update(['agreed_outcome' => self::AUTH_API]);

        $newer = null;
        GoalRequirement::saved(function () use (&$newer, $goal): void {
            $newer ??= LearningPath::factory()->for($goal)->create([
                'generation_mode' => PathGenerationMode::Personalized,
                'status' => PathStatus::Completed,
                'total_estimated_minutes' => 0,
            ]);
        });

        $this->post(route('revision.apply', $goal))
            ->assertRedirect(route('path.show', $goal))
            ->assertSessionHas('status');

        $this->assertNotNull($newer);
        $this->assertSame($before, $this->snapshot($path));
    }

    public function test_goal_without_a_path_has_no_preview(): void
    {
        $learner = $this->selectSeeded('django-api-builder');
        $this->post(route('goals.store-description'), ['description' => self::TASK_API]);
        $goal = $learner->goals()->sole();

        $this->get(route('revision.preview', $goal))->assertRedirect(route('gap.show', $goal));
        $this->post(route('revision.apply', $goal))->assertRedirect(route('gap.show', $goal));
        $this->assertSame(0, $goal->paths()->count());
    }

    public function test_draft_goal_edit_goes_to_the_outcome_page(): void
    {
        $learner = $this->selectSeeded('django-api-builder');
        $this->post(route('goals.store-description'), ['description' => self::TASK_API]);
        $goal = $learner->goals()->sole();

        $this->get(route('goals.edit', $goal))->assertRedirect(route('goals.outcome', $goal));

        $this->put(route('goals.update', $goal), ['outcome' => self::AUTH_API])
            ->assertRedirect(route('gap.show', $goal));
        $this->assertSame(self::AUTH_API, $goal->refresh()->agreed_outcome);
    }

    public function test_goal_update_validates_the_outcome(): void
    {
        [$goal] = $this->builtPathWithListCompleted();

        $this->from(route('goals.edit', $goal))
            ->put(route('goals.update', $goal), ['outcome' => '   '])
            ->assertRedirect(route('goals.edit', $goal))
            ->assertSessionHasErrors('outcome');

        $this->put(route('goals.update', $goal), ['outcome' => str_repeat('a', 501)])
            ->assertSessionHasErrors('outcome');

        $this->assertSame(self::TASK_API, $goal->refresh()->agreed_outcome);
    }

    public function test_other_learners_goal_is_404_on_every_revision_route(): void
    {
        [$goal] = $this->builtPathWithListCompleted();
        $other = Learner::factory()->create();
        $this->withSession([CurrentLearner::SESSION_KEY => $other->id]);

        $this->get(route('goals.edit', $goal))->assertNotFound();
        $this->put(route('goals.update', $goal), ['outcome' => self::AUTH_API])->assertNotFound();
        $this->put(route('goals.update', $goal), ['outcome' => ''])->assertNotFound();
        $this->post(route('path.retry', $goal))->assertNotFound();
        $this->get(route('revision.preview', $goal))->assertNotFound();
        $this->post(route('revision.apply', $goal))->assertNotFound();

        $this->assertSame(self::TASK_API, $goal->refresh()->agreed_outcome);
    }

    public function test_revision_routes_need_a_learner(): void
    {
        [$goal] = $this->builtPathWithListCompleted();
        $this->flushSession();

        $this->get(route('revision.preview', $goal))->assertRedirect(route('learners.index'));
        $this->post(route('revision.apply', $goal))->assertRedirect(route('learners.index'));
        $this->post(route('path.retry', $goal))->assertRedirect(route('learners.index'));
        $this->get(route('goals.edit', $goal))->assertRedirect(route('learners.index'));
    }

    public function test_preview_and_apply_allow_a_slow_llm_more_than_the_default_time_limit(): void
    {
        [$goal] = $this->builtPathWithListCompleted();
        $original = ini_get('max_execution_time');

        try {
            set_time_limit(30);
            $this->get(route('revision.preview', $goal))->assertOk();
            $this->assertGreaterThanOrEqual(60, (int) ini_get('max_execution_time'));

            set_time_limit(30);
            $this->post(route('revision.apply', $goal))->assertRedirect(route('path.show', $goal));
            $this->assertGreaterThanOrEqual(60, (int) ini_get('max_execution_time'));

            // An unlimited run stays unlimited.
            set_time_limit(0);
            $this->get(route('revision.preview', $goal))->assertOk();
            $this->assertSame(0, (int) ini_get('max_execution_time'));
        } finally {
            set_time_limit((int) $original);
        }
    }

    public function test_dropped_completed_step_is_left_out_of_progress_and_the_current_list(): void
    {
        $learner = Learner::factory()->create();
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id]);
        $goal = Goal::factory()->for($learner)->create([
            'agreed_outcome' => self::TASK_API,
            'status' => GoalStatus::Active,
        ]);
        $path = LearningPath::factory()->for($goal)->create([
            'generation_mode' => PathGenerationMode::Personalized,
            'status' => PathStatus::Active,
            'total_estimated_minutes' => 50,
        ]);
        $dropped = $this->makeStep($path, 'testing:feature-tests', 'Write a feature test for GET /tasks', 30, 1, completed: true);
        $list = $this->makeStep($path, self::LIST, 'Build a list endpoint', 20, 2);

        $revisions = app(PathRevisionService::class);
        $candidate = new PersonalizedPathResult([$this->plannedFrom($list)], PathGenerationMode::Personalized, null);
        $revisions->apply($path, $revisions->preview($path, $candidate));
        $this->assertTrue(PathRevisionService::isNoLongerPartOfGoal($dropped->refresh()));

        $summary = app(ProgressService::class)->summary($path->refresh());
        $this->assertSame([], $summary->completedStepIds);
        $this->assertSame($list->id, $summary->nextStepId);
        $this->assertSame(20, $summary->totalMinutes);
        $this->assertSame(20, $summary->remainingMinutes);
        $this->assertFalse($summary->isComplete);
        $this->assertSame(0, app(ProgressService::class)->progressPercent($path));

        $html = (string) $this->get(route('path.show', $goal))
            ->assertOk()
            ->assertSeeText('Total estimated time: 20 minutes')
            ->assertSeeText('0 of 1 step completed')
            ->assertSee(PathRevisionService::NO_LONGER_PART)
            ->assertSee($dropped->title)
            ->getContent();
        $this->assertStringNotContainsString('id="step-'.$dropped->id.'"', $html);
        $this->assertStringContainsString('id="step-'.$list->id.'"', $html);

        // Completing the only current step completes the path; the history entry does not count.
        $this->post(route('steps.complete', $list))->assertRedirect(route('path.show', $goal));
        $this->assertSame(PathStatus::Completed, $path->refresh()->status);
        $this->assertSame(GoalStatus::Completed, $goal->refresh()->status);
        $summary = app(ProgressService::class)->summary($path);
        $this->assertSame([$list->id], $summary->completedStepIds);
        $this->assertSame(100, app(ProgressService::class)->progressPercent($path));

        $this->get(route('path.show', $goal))
            ->assertOk()
            ->assertSeeText('1 of 1 step completed')
            ->assertSee(PathRevisionService::NO_LONGER_PART);
    }

    /**
     * The Django API Builder describes the task API, builds the basic path
     * (the LLM is disabled in tests) and completes the list endpoint step.
     *
     * @return array{Goal, LearningPath}
     */
    private function builtPathWithListCompleted(): array
    {
        $learner = $this->selectSeeded('django-api-builder');
        $this->post(route('goals.store-description'), ['description' => self::TASK_API]);
        $goal = $learner->goals()->sole();
        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));
        $path = $goal->paths()->sole();

        $this->post(route('steps.complete', $this->stepFor($path, self::LIST)))->assertRedirect(route('path.show', $goal));
        $this->assertSame(StepStatus::Pending, $this->stepFor($path, self::CREATE)->status);

        return [$goal->refresh(), $path->refresh()];
    }

    private function selectSeeded(string $slug): Learner
    {
        $this->seed(LearnerSeeder::class);
        $learner = Learner::query()->where('slug', $slug)->firstOrFail();
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id]);

        return $learner;
    }

    /**
     * The stored steps with personalized text, keys and order unchanged.
     */
    private function personalized(LearningPath $path): PersonalizedPathResult
    {
        $steps = [];
        foreach ($path->steps()->get() as $step) {
            $steps[] = new PlannedStep(
                $step->outcome_key,
                $step->skill_label,
                'Personalized: '.$step->title,
                'Personalized: '.$step->exercise,
                'Personalized for your Django experience.',
                $step->estimated_minutes,
                $step->completion_criterion,
                $step->goal_requirement_id,
                (bool) $step->is_optional,
            );
        }

        return new PersonalizedPathResult($steps, PathGenerationMode::Personalized, null);
    }

    private function llmThatChangesTheGoal(Goal $goal, string $outcome): LlmClientInterface
    {
        return new class($goal->id, $outcome) implements LlmClientInterface
        {
            public function __construct(private readonly int $goalId, private readonly string $outcome) {}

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
                Goal::query()->whereKey($this->goalId)->update(['agreed_outcome' => $this->outcome]);

                throw new LlmUnavailableException(LlmFailureReason::Transport);
            }
        };
    }

    private function makeStep(LearningPath $path, string $key, string $title, int $minutes, int $sortOrder, bool $completed = false): LearningStep
    {
        return LearningStep::factory()->for($path, 'path')->create([
            'goal_requirement_id' => null,
            'outcome_key' => $key,
            'skill_label' => 'Laravel',
            'title' => $title,
            'exercise' => $title.'.',
            'rationale' => 'Your goal needs '.$key.'.',
            'estimated_minutes' => $minutes,
            'completion_criterion' => 'It works.',
            'status' => $completed ? StepStatus::Completed : StepStatus::Pending,
            'sort_order' => $sortOrder,
            'completed_at' => $completed ? Carbon::parse('2026-12-01 10:00:00') : null,
            'is_optional' => false,
        ]);
    }

    private function plannedFrom(LearningStep $s): PlannedStep
    {
        return new PlannedStep($s->outcome_key, $s->skill_label, $s->title, $s->exercise, $s->rationale, $s->estimated_minutes, $s->completion_criterion, $s->goal_requirement_id, (bool) $s->is_optional);
    }

    private function stepFor(LearningPath $path, string $key): LearningStep
    {
        return $path->steps()->where('outcome_key', $key)->sole();
    }

    private function skill(string $name): Skill
    {
        return Skill::query()->where('name', $name)->firstOrFail();
    }

    /**
     * The HTML of the first element with the class, up to the next section.
     */
    private function section(string $html, string $class): string
    {
        $start = strpos($html, 'class="'.$class);
        $this->assertNotFalse($start, "No {$class} section.");
        $end = strpos($html, '</section>', $start);

        return substr($html, $start, ($end === false ? strlen($html) : $end) - $start);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function snapshot(LearningPath $path): array
    {
        return array_values($path->steps()->orderBy('id')->get()
            ->map(fn (LearningStep $s): array => array_intersect_key($s->attributesToArray(), array_flip([
                'id', 'outcome_key', 'title', 'exercise', 'rationale', 'status', 'sort_order', 'completed_at', 'estimated_minutes',
            ])))
            ->all());
    }
}
