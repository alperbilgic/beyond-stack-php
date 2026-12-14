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
use App\Enums\GapStatus;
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
use Illuminate\Testing\TestResponse;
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

    private const STORAGE_API = 'Build a Laravel API that lists tasks and accepts a new task, and stores tasks in a relational database.';

    private const STORAGE = 'sql:task-storage';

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
        $html = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))->assertOk()->getContent();

        $this->applyShown($goal, $html)->assertRedirect(route('path.show', $goal));

        $list->refresh();
        $this->assertSame(StepStatus::Completed, $list->status);
        $this->assertSame($completedAt, $list->completed_at?->toDateTimeString());
        $auth = $path->steps()->where('outcome_key', self::AUTH)->sole();
        $this->assertSame(StepStatus::Pending, $auth->status);
        $this->assertSame(1, $goal->paths()->count());
        $this->assertSame(
            $goal->requirements()->where('capability_key', self::AUTH)->sole()->id,
            $auth->goal_requirement_id,
            'The new step links to the requirement stored on apply.',
        );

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

        $this->applyShown($goal, $html)->assertRedirect(route('path.show', $goal));
        $this->assertSame(1, $path->steps()->where('outcome_key', 'testing:feature-tests')->count());
        $this->assertSame(1, $goal->paths()->count());
    }

    public function test_gap_only_change_is_previewed_and_applied(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $before = $this->snapshot($path);

        // The builder knows SQL, so storage carries over and the exercises stay the same.
        $this->put(route('goals.update', $goal), ['outcome' => self::STORAGE_API])
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'goal']));
        $html = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))
            ->assertOk()
            ->assertDontSee('No changes')
            ->assertSee('action="'.route('revision.apply', $goal).'"', false)
            ->getContent();
        $gap = $this->section($html, 'diff-gap');
        $this->assertStringContainsString('SQL', $gap);
        $this->assertStringContainsString('Carries over', $gap);
        $this->assertSame(0, $goal->requirements()->where('capability_key', self::STORAGE)->count(), 'The preview stores nothing.');

        $this->applyShown($goal, $html)->assertRedirect(route('path.show', $goal));

        $storage = $goal->requirements()->where('capability_key', self::STORAGE)->sole();
        $this->assertSame(GapStatus::CarriesOver, $storage->gap_status);
        $this->assertSame($before, $this->snapshot($path), 'The exercises stay the same.');
        $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))->assertSee('No changes');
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

        $this->applyShown($goal, $html)->assertRedirect(route('path.show', $goal));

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
            fn (LearningStep $s): PlannedStep => $this->plannedFrom($s),
            $path->steps()->get()->all(),
        );
        FakeLlmClient::bind()->willPersonalize(FakeLlmClient::steps(...array_values($same)));

        $this->post(route('path.retry', $goal));
        $html = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))
            ->assertOk()
            ->assertSee('Basic path (LLM unavailable)')
            ->assertSee('Personalized path')
            ->assertDontSee('No changes')
            ->assertSee('action="'.route('revision.apply', $goal).'"', false)
            ->getContent();

        $this->applyShown($goal, $html)->assertRedirect(route('path.show', $goal));
        $this->assertSame(PathGenerationMode::Personalized, $path->refresh()->generation_mode);
    }

    public function test_instructions_only_revision_previews_and_applies(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $list = $this->stepFor($path, self::LIST);
        $create = $this->stepFor($path, self::CREATE);
        $completedAt = $list->completed_at?->toDateTimeString();
        $fake = FakeLlmClient::bind()->willPersonalize(FakeLlmClient::steps(...array_map(
            fn (LearningStep $s): PlannedStep => $this->plannedFrom($s),
            $path->steps()->orderBy('sort_order')->get()->all(),
        )));
        $this->applyShown($goal, (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))->getContent())
            ->assertRedirect(route('path.show', $goal));
        $this->assertSame(PathGenerationMode::Personalized, $path->refresh()->generation_mode);

        // The LLM now words only the pending step's instructions differently.
        $instructions = ['Add a store action to your task controller.', 'Validate that the request has a title.', 'Return the new task as JSON with status 201.'];
        $this->assertNotSame($instructions, $create->instructionList());
        $fake->willPersonalize(FakeLlmClient::steps(...array_map(
            fn (LearningStep $s): PlannedStep => $s->id === $create->id
                ? PlannedStep::fromArray(['instructions' => $instructions] + $this->plannedFrom($s)->toArray())
                : $this->plannedFrom($s),
            $path->steps()->orderBy('sort_order')->get()->all(),
        )));

        $response = $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))->assertOk()->assertDontSee('No changes');
        $html = (string) $response->getContent();
        $this->assertStringContainsString(e($create->title), $this->section($html, 'diff-revised'));
        /** @var list<array<string, mixed>> $revisedItems */
        $revisedItems = $response->viewData('revisedItems');
        $this->assertCount(1, $revisedItems);
        $this->assertSame($create->id, $revisedItems[0]['step']->id);
        $this->assertTrue($revisedItems[0]['instructionsChanged']);
        $this->assertTrue($revisedItems[0]['textChanged']);
        $this->assertFalse($revisedItems[0]['criterionChanged']);

        $this->applyShown($goal, $html)->assertRedirect(route('path.show', $goal));

        $this->assertSame($instructions, $create->refresh()->instructionList());
        $this->assertSame(StepStatus::Pending, $create->status);
        $list->refresh();
        $this->assertSame(StepStatus::Completed, $list->status);
        $this->assertSame($completedAt, $list->completed_at?->toDateTimeString());
    }

    public function test_unchanged_instructions_are_not_marked_changed(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $create = $this->stepFor($path, self::CREATE);
        FakeLlmClient::bind()->willPersonalize($this->personalized($path));

        $response = $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))->assertOk();

        /** @var list<array<string, mixed>> $revisedItems */
        $revisedItems = $response->viewData('revisedItems');
        $item = collect($revisedItems)->firstWhere(fn (array $i): bool => $i['step']->id === $create->id);
        $this->assertNotNull($item);
        $this->assertFalse($item['instructionsChanged']);
        $this->assertTrue($item['textChanged']);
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
        $before = $this->snapshot($path);
        $requirements = $this->requirementsOf($goal);

        // The learner previews adding authentication...
        $this->put(route('goals.update', $goal), ['outcome' => self::AUTH_API]);
        $html = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))->assertOk()->getContent();
        $this->assertStringContainsString('Restrict', $this->section($html, 'diff-added'));

        // ...then, in another tab, takes authentication out again.
        $this->put(route('goals.update', $goal), ['outcome' => self::TASK_API]);

        // Applying the first tab's form changes nothing and asks for a new
        // look; form data naming steps or a candidate is ignored.
        $this->applyShown($goal, $html, [
            'source' => 'goal',
            'candidate' => ['steps' => [['outcomeKey' => self::AUTH]]],
            'added' => [self::AUTH],
            'removedStepIds' => [$this->stepFor($path, self::LIST)->id],
        ])
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))
            ->assertSessionHas('status');

        $this->assertSame($before, $this->snapshot($path));
        $this->assertSame($requirements, $this->requirementsOf($goal));

        // The recomputed preview shows the current goal: nothing to apply.
        $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))->assertSee('No changes');
    }

    public function test_apply_needs_a_shown_preview_and_never_calls_the_llm(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $before = $this->snapshot($path);
        $goal->refresh()->update(['agreed_outcome' => self::AUTH_API]);
        $fake = FakeLlmClient::bind()->willPersonalize($this->personalized($path));

        $this->post(route('revision.apply', $goal), ['source' => 'goal'])
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))
            ->assertSessionHas('status');
        $this->post(route('revision.apply', $goal), ['preview' => 'not-a-shown-preview'])
            ->assertRedirect(route('revision.preview', $goal));

        $this->assertSame(0, $fake->calls('personalizePath'));
        $this->assertSame($before, $this->snapshot($path));
        $this->assertSame(0, $goal->requirements()->where('capability_key', self::AUTH)->count());
    }

    public function test_each_preview_form_applies_the_revision_it_showed(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $create = $this->stepFor($path, self::CREATE);

        $fake = FakeLlmClient::bind()->willPersonalize($this->personalized($path, 'First tab: '));
        $first = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))->assertOk()->getContent();

        $fake->willPersonalize($this->personalized($path, 'Second tab: '));
        $second = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))->assertOk()->getContent();
        $this->assertStringContainsString(e('Second tab: '.$create->title), $second);

        $this->applyShown($goal, $first)->assertRedirect(route('path.show', $goal));

        $this->assertSame('First tab: '.$create->title, $create->refresh()->title);
    }

    public function test_repeating_an_applied_submission_changes_nothing(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $fake = FakeLlmClient::bind()->willPersonalize($this->personalized($path));
        $html = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))->assertOk()->getContent();
        $this->applyShown($goal, $html)->assertRedirect(route('path.show', $goal));
        $applied = $this->snapshot($path);

        $fake->willPersonalize($this->personalized($path, 'Again: '));
        $this->applyShown($goal, $html)
            ->assertRedirect(route('path.show', $goal))
            ->assertSessionHas('status', 'This revision is already applied.');

        $this->assertSame($applied, $this->snapshot($path));
        $this->assertSame(1, $fake->calls('personalizePath'), 'Only the preview asked the LLM.');
    }

    public function test_preview_then_keep_my_current_path_leaves_requirements_and_step_links(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted(self::AUTH_API);
        $auth = $this->stepFor($path, self::AUTH);
        $this->assertNotNull($auth->goal_requirement_id);
        $requirements = $this->requirementsOf($goal);
        $links = $this->linksOf($path);

        // The edit drops authentication from the goal.
        $this->put(route('goals.update', $goal), ['outcome' => self::TASK_API])
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'goal']));
        $html = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))
            ->assertOk()
            ->assertSee('Keep my current path')
            ->getContent();
        $this->assertStringContainsString(e($auth->title), $this->section($html, 'diff-removed'));

        $this->assertSame($requirements, $this->requirementsOf($goal));
        $this->assertSame($links, $this->linksOf($path));

        // Keep my current path.
        $this->get(route('path.show', $goal))->assertOk()->assertSee($auth->title);
        $this->assertSame($requirements, $this->requirementsOf($goal));
        $this->assertSame($links, $this->linksOf($path));

        // Applying stores the gap and drops the pending step with it.
        $this->applyShown($goal, $html)->assertRedirect(route('path.show', $goal));
        $this->assertSame(0, $goal->requirements()->where('capability_key', self::AUTH)->count());
        $this->assertSame(0, $path->steps()->where('outcome_key', self::AUTH)->count());
        $list = $this->stepFor($path, self::LIST);
        $this->assertSame($links[$list->id], $list->goal_requirement_id);
    }

    public function test_path_after_the_revision_matches_the_applied_path(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $list = $this->stepFor($path, self::LIST);
        $list->update(['is_optional' => true]);
        $stored = [$list->title, $list->estimated_minutes, true];
        $steps = [];
        foreach ($path->steps()->orderBy('sort_order')->get() as $step) {
            $steps[] = new PlannedStep(
                $step->outcome_key,
                $step->skill_label,
                'Personalized: '.$step->title,
                $step->exercise,
                $step->rationale,
                $step->estimated_minutes + 7,
                $step->completion_criterion,
                $step->goal_requirement_id,
                false,
                $step->instructionList(),
            );
        }
        FakeLlmClient::bind()->willPersonalize(FakeLlmClient::steps(...$steps));

        $html = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))->assertOk()->getContent();
        $after = $this->section($html, 'revision-after');
        $this->assertStringContainsString(e($list->title), $after);
        $this->assertStringNotContainsString(e('Personalized: '.$list->title), $after);
        $this->assertStringContainsString('Optional', $after);

        $this->applyShown($goal, $html)->assertRedirect(route('path.show', $goal));

        $expected = '';
        foreach ($path->steps()->get()->sortBy('sort_order') as $step) {
            $expected .= $step->title.' ('.$step->estimated_minutes.' minutes)'.($step->is_optional ? ' Optional' : '')."\n";
        }
        $this->assertSame($expected, $this->afterListText($after));
        $list->refresh();
        $this->assertSame($stored, [$list->title, $list->estimated_minutes, (bool) $list->is_optional], 'The completed step keeps its stored values.');
    }

    public function test_outage_warning_follows_the_candidate_not_the_source(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $llm = $this->switchableLlm();
        app()->instance(LlmClientInterface::class, $llm);

        // A basic path and the LLM still down: every source warns.
        foreach ([[], ['source' => 'goal'], ['source' => 'gap'], ['source' => 'retry'], ['source' => 'review']] as $query) {
            $this->get(route('revision.preview', ['goal' => $goal, ...$query]))
                ->assertOk()
                ->assertSee('The LLM is still unavailable');
        }

        // The LLM is back: no warning.
        $llm->next = $this->personalized($path);
        $html = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))
            ->assertDontSee('The LLM is still unavailable')
            ->assertDontSee('The LLM is unavailable')
            ->getContent();
        $this->applyShown($goal, $html)->assertRedirect(route('path.show', $goal));
        $this->assertSame(PathGenerationMode::Personalized, $path->refresh()->generation_mode);

        // A personalized path and the LLM down again: every source warns.
        $llm->next = null;
        foreach ([[], ['source' => 'goal'], ['source' => 'retry']] as $query) {
            $this->get(route('revision.preview', ['goal' => $goal, ...$query]))
                ->assertOk()
                ->assertSee('The LLM is unavailable, so this revision uses a Basic path (LLM unavailable)');
        }
    }

    public function test_criterion_only_change_is_shown(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $create = $this->stepFor($path, self::CREATE);
        $steps = array_map(
            fn (LearningStep $s): PlannedStep => new PlannedStep($s->outcome_key, $s->skill_label, $s->title, $s->exercise, $s->rationale, $s->estimated_minutes, $s->id === $create->id ? 'A test posts a task and gets 201.' : $s->completion_criterion, $s->goal_requirement_id, (bool) $s->is_optional, $s->instructionList()),
            $path->steps()->orderBy('sort_order')->get()->all(),
        );
        FakeLlmClient::bind()->willPersonalize(FakeLlmClient::steps(...array_values($steps)));

        $html = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))->assertOk()->getContent();
        $revised = $this->section($html, 'diff-revised');
        $this->assertStringContainsString('Done when: A test posts a task and gets 201.', $revised);
        $this->assertStringContainsString(e('Was: '.$create->completion_criterion), $revised);
    }

    public function test_gap_changed_while_the_candidate_was_generated_is_not_applied(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $before = $this->snapshot($path);
        $goal->refresh()->update(['agreed_outcome' => self::AUTH_API]);

        // Another request changes the goal while the LLM works on this preview.
        app()->instance(LlmClientInterface::class, $this->llmThatChangesTheGoal($goal, self::TASK_API.' Store tasks in SQL.'));
        $html = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))->assertOk()->getContent();

        $this->applyShown($goal, $html, ['source' => 'goal'])
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))
            ->assertSessionHas('status');

        $this->assertSame($before, $this->snapshot($path));
        $this->assertSame(0, $goal->requirements()->where('capability_key', self::AUTH)->count());
    }

    public function test_superseded_path_redirects_to_the_current_path(): void
    {
        [$goal, $path] = $this->builtPathWithListCompleted();
        $before = $this->snapshot($path);
        $goal->refresh()->update(['agreed_outcome' => self::AUTH_API]);
        $html = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))->assertOk()->getContent();

        $newer = null;
        GoalRequirement::saved(function () use (&$newer, $goal): void {
            $newer ??= LearningPath::factory()->for($goal)->create([
                'generation_mode' => PathGenerationMode::Personalized,
                'status' => PathStatus::Completed,
                'total_estimated_minutes' => 0,
            ]);
        });

        $this->applyShown($goal, $html)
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

    public function test_preview_allows_a_slow_llm_more_than_the_default_time_limit(): void
    {
        [$goal] = $this->builtPathWithListCompleted();
        $original = ini_get('max_execution_time');

        try {
            set_time_limit(30);
            $this->get(route('revision.preview', $goal))->assertOk();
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
    private function builtPathWithListCompleted(string $outcome = self::TASK_API): array
    {
        $learner = $this->selectSeeded('django-api-builder');
        $this->post(route('goals.store-description'), ['description' => $outcome]);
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
    private function personalized(LearningPath $path, string $prefix = 'Personalized: '): PersonalizedPathResult
    {
        $steps = [];
        foreach ($path->steps()->get() as $step) {
            $steps[] = new PlannedStep(
                $step->outcome_key,
                $step->skill_label,
                $prefix.$step->title,
                $prefix.$step->exercise,
                'Personalized for your Django experience.',
                $step->estimated_minutes,
                $step->completion_criterion,
                $step->goal_requirement_id,
                (bool) $step->is_optional,
                $step->instructionList(),
            );
        }

        return FakeLlmClient::steps(...$steps);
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

    /**
     * An LLM client that answers with $next, or is unavailable while it is
     * null. Tests change $next on the bound instance between requests.
     */
    private function switchableLlm(): object
    {
        return new class implements LlmClientInterface
        {
            public ?PersonalizedPathResult $next = null;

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
                return $this->next ?? throw new LlmUnavailableException(LlmFailureReason::Transport);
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
        return new PlannedStep($s->outcome_key, $s->skill_label, $s->title, $s->exercise, $s->rationale, $s->estimated_minutes, $s->completion_criterion, $s->goal_requirement_id, (bool) $s->is_optional, $s->instructionList());
    }

    /**
     * Posts the apply form of the preview page, with its shown-preview token.
     *
     * @param  array<string, mixed>  $extra
     */
    private function applyShown(Goal $goal, string $previewHtml, array $extra = []): TestResponse
    {
        $this->assertSame(1, preg_match('/name="preview" value="([^"]+)"/', $previewHtml, $m), 'The preview has no apply form.');

        return $this->post(route('revision.apply', $goal), ['preview' => $m[1], ...$extra]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function requirementsOf(Goal $goal): array
    {
        return array_values($goal->requirements()->orderBy('id')->get()->map(fn (GoalRequirement $r): array => $r->attributesToArray())->all());
    }

    /**
     * @return array<int, ?int> goal_requirement_id by step id
     */
    private function linksOf(LearningPath $path): array
    {
        /** @var array<int, ?int> */
        return $path->steps()->orderBy('id')->pluck('goal_requirement_id', 'id')->all();
    }

    /**
     * The "after" list as text, without its Completed and New badges: one
     * "title (n minutes)[ Optional]" line per step.
     */
    private function afterListText(string $html): string
    {
        $end = strpos($html, '</ol>');
        $list = substr($html, 0, $end === false ? strlen($html) : $end);
        preg_match_all('/<li>(.*?)<\/li>/s', $list, $items);

        $text = '';
        foreach ($items[1] as $item) {
            $withoutStatus = (string) preg_replace('/<span class="badge badge-(success|info)">[^<]*<\/span>/', '', $item);
            $line = preg_replace('/\s+/', ' ', trim(strip_tags($withoutStatus)));
            $text .= html_entity_decode((string) $line, ENT_QUOTES)."\n";
        }

        return $text;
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
