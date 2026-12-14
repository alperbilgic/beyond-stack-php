<?php

declare(strict_types=1);

namespace Tests\Feature\Path;

use App\Data\PlannedStep;
use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Enums\PathGenerationMode;
use App\Enums\PathStatus;
use App\Enums\RequirementSource;
use App\Enums\SkillLevel;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearningPath;
use App\Models\LearningStep;
use App\Models\Skill;
use App\Support\CurrentLearner;
use Database\Seeders\LearnerSeeder;
use Database\Seeders\SkillCatalogSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class PathPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_path_page_shows_first_actionable_step_and_total_time(): void
    {
        $this->seed(LearnerSeeder::class);
        $learner = Learner::query()->where('slug', 'django-api-builder')->firstOrFail();
        $restApi = Skill::query()->where('name', 'REST API')->firstOrFail();

        $goal = Goal::factory()->for($learner)->create([
            'raw_input' => 'Build a task API in Laravel',
            'agreed_outcome' => 'Build a Laravel API that lists tasks and accepts a new task.',
            'status' => GoalStatus::Active,
        ]);

        GoalRequirement::factory()->for($goal)->create([
            'skill_id' => $restApi->id,
            'capability_key' => 'http:request-basics',
            'source' => RequirementSource::Outcome,
            'required_level' => SkillLevel::FollowExample,
            'gap_status' => GapStatus::CarriesOver,
            'skip_reason' => 'Carried over from Django: Implemented REST endpoints for a task tracker.',
        ]);

        $path = LearningPath::factory()->for($goal)->create([
            'generation_mode' => PathGenerationMode::Personalized,
            'total_estimated_minutes' => 50,
            'status' => PathStatus::Active,
        ]);

        $step1 = LearningStep::factory()->for($path, 'path')->create([
            'outcome_key' => 'laravel:list-endpoint',
            'skill_label' => 'PHP Routing',
            'title' => 'Port a list endpoint you have written before',
            'exercise' => 'Create GET /tasks in Laravel.',
            'rationale' => 'Built REST endpoints with Django REST framework, so skip HTTP basics and port directly.',
            'estimated_minutes' => 20,
            'completion_criterion' => 'A request returns two example tasks as JSON.',
            'status' => StepStatus::Pending,
            'sort_order' => 1,
            'is_optional' => false,
        ]);

        LearningStep::factory()->for($path, 'path')->create([
            'outcome_key' => 'laravel:create-endpoint',
            'skill_label' => 'PHP Validation',
            'title' => 'Accept a new task with POST /tasks',
            'exercise' => 'Validate the payload and return 201.',
            'rationale' => 'Builds on your list endpoint.',
            'estimated_minutes' => 30,
            'completion_criterion' => 'POST /tasks returns 201 with the created task.',
            'status' => StepStatus::Pending,
            'sort_order' => 2,
            'is_optional' => false,
        ]);

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee('Build a Laravel API that lists tasks and accepts a new task.')
            ->assertSee('PHP Routing')
            ->assertSee('Port a list endpoint you have written before')
            ->assertSee('Create GET /tasks in Laravel.')
            ->assertSee('Built REST endpoints with Django REST framework, so skip HTTP basics and port directly.')
            ->assertSee('20 minutes')
            ->assertSee('A request returns two example tasks as JSON.')
            ->assertSee('Check the criterion first: '.$step1->completion_criterion)
            ->assertSeeText('Total estimated time: 50 minutes')
            ->assertSeeText('Time left: 50 minutes')
            ->assertSee('What counted toward this goal')
            ->assertSee('REST API')
            ->assertSee('Carried over from Django: Implemented REST endpoints for a task tracker.')
            ->assertDontSee('Basic path (LLM unavailable)')
            ->assertDontSee('Retry personalization');
    }

    public function test_basic_path_label_and_retry_button(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->for($learner)->create([
            'agreed_outcome' => 'Build a Laravel API that lists tasks.',
            'status' => GoalStatus::Active,
        ]);
        $path = LearningPath::factory()->for($goal)->create([
            'generation_mode' => PathGenerationMode::BasicFallback,
            'fallback_reason' => 'transport',
            'total_estimated_minutes' => 20,
            'status' => PathStatus::Active,
        ]);
        $step = LearningStep::factory()->for($path, 'path')->create([
            'estimated_minutes' => 20,
            'status' => StepStatus::Pending,
            'sort_order' => 1,
            'is_optional' => false,
        ]);

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee('Basic path (LLM unavailable)')
            ->assertSee('You can start this basic path now or retry personalization when the LLM is available.')
            ->assertSee('<form method="POST" action="'.route('path.retry', $goal).'">', false)
            ->assertSee('Retry personalization</button>', false);

        // Once completed, the banner does not tell the learner to "start this basic path now".
        $step->update(['status' => StepStatus::Completed, 'completed_at' => now()]);
        $path->update(['status' => PathStatus::Completed]);
        $goal->update(['status' => GoalStatus::Completed]);

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee('Basic path (LLM unavailable)')
            ->assertDontSee('You can start this basic path now')
            ->assertSee('Retry personalization');
    }

    public function test_mark_complete_then_return_shows_next(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->for($learner)->create([
            'agreed_outcome' => 'Build a Laravel API that lists tasks and accepts a new task.',
            'status' => GoalStatus::Active,
        ]);
        $path = LearningPath::factory()->for($goal)->create([
            'total_estimated_minutes' => 50,
            'status' => PathStatus::Active,
        ]);

        $step1 = LearningStep::factory()->for($path, 'path')->create([
            'title' => 'Port a list endpoint you have written before',
            'exercise' => 'Create GET /tasks in Laravel.',
            'estimated_minutes' => 20,
            'completion_criterion' => 'A request returns two example tasks as JSON.',
            'status' => StepStatus::Pending,
            'sort_order' => 1,
            'is_optional' => false,
        ]);
        $step2 = LearningStep::factory()->for($path, 'path')->create([
            'title' => 'Create a new task endpoint',
            'exercise' => 'Create POST /tasks in Laravel.',
            'estimated_minutes' => 30,
            'completion_criterion' => 'POST /tasks returns 201.',
            'status' => StepStatus::Pending,
            'sort_order' => 2,
            'is_optional' => false,
        ]);

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->post(route('steps.complete', $step1))
            ->assertRedirect(route('path.show', $goal));

        $firstCompletedAt = $step1->fresh()->completed_at;
        $this->assertSame(StepStatus::Completed, $step1->fresh()->status);
        $this->assertNotNull($firstCompletedAt);

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee('Port a list endpoint you have written before')
            ->assertSee('Completed')
            ->assertSee('Create a new task endpoint')
            ->assertSee('Create POST /tasks in Laravel.')
            ->assertSee('Check the criterion first: '.$step2->completion_criterion)
            ->assertSeeText('Total estimated time: 50 minutes')
            ->assertSeeText('Time left: 30 minutes');

        // Repeated submit changes nothing.
        $this->travel(5)->minutes();
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->post(route('steps.complete', $step1))
            ->assertRedirect(route('path.show', $goal));

        $this->assertTrue($firstCompletedAt->equalTo($step1->fresh()->completed_at));
    }

    public function test_completion_summary_lists_accomplishments(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->for($learner)->create([
            'agreed_outcome' => 'Build a Laravel API that lists tasks and accepts a new task.',
            'status' => GoalStatus::Active,
        ]);
        $path = LearningPath::factory()->for($goal)->create([
            'total_estimated_minutes' => 50,
            'status' => PathStatus::Active,
        ]);

        $step1 = LearningStep::factory()->for($path, 'path')->create([
            'skill_label' => 'PHP Routing',
            'title' => 'Port a list endpoint you have written before',
            'completion_criterion' => 'A request returns two example tasks as JSON.',
            'estimated_minutes' => 20,
            'status' => StepStatus::Completed,
            'completed_at' => now()->subMinutes(20),
            'sort_order' => 1,
            'is_optional' => false,
        ]);
        $step2 = LearningStep::factory()->for($path, 'path')->create([
            'skill_label' => 'PHP Validation',
            'title' => 'Create a new task endpoint',
            'completion_criterion' => 'POST /tasks returns 201.',
            'estimated_minutes' => 30,
            'status' => StepStatus::Pending,
            'sort_order' => 2,
            'is_optional' => false,
        ]);

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->post(route('steps.complete', $step2))
            ->assertRedirect(route('path.show', $goal));

        $this->assertSame(PathStatus::Completed, $path->fresh()->status);
        $this->assertSame(GoalStatus::Completed, $goal->fresh()->status);

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee('Path completed')
            ->assertSee($step1->title)
            ->assertSee($step1->completion_criterion)
            ->assertSee($step2->title)
            ->assertSee($step2->completion_criterion)
            ->assertSeeText('Total estimated time: 50 minutes')
            ->assertSeeText('Time left: 0 minutes');
    }

    public function test_other_learners_step_and_goal_are_404(): void
    {
        $learnerA = Learner::factory()->create(['display_name' => 'Learner A']);
        $learnerB = Learner::factory()->create(['display_name' => 'Learner B']);

        $goalB = Goal::factory()->for($learnerB)->create([
            'agreed_outcome' => 'Learner B secret goal',
            'status' => GoalStatus::Active,
        ]);
        $pathB = LearningPath::factory()->for($goalB)->create([
            'total_estimated_minutes' => 20,
            'status' => PathStatus::Active,
        ]);
        $stepB = LearningStep::factory()->for($pathB, 'path')->create([
            'title' => 'Learner B step',
            'estimated_minutes' => 20,
            'status' => StepStatus::Pending,
            'sort_order' => 1,
            'is_optional' => false,
        ]);

        $this->withSession([CurrentLearner::SESSION_KEY => $learnerA->id])
            ->get(route('path.show', $goalB))
            ->assertNotFound()
            ->assertDontSee('Learner B secret goal');

        $this->withSession([CurrentLearner::SESSION_KEY => $learnerA->id])
            ->post(route('steps.complete', $stepB))
            ->assertNotFound();

        $this->assertSame(StepStatus::Pending, $stepB->fresh()->status);
        $this->assertNull($stepB->fresh()->completed_at);

        // Overflowed numeric ids return 404 rather than raising a TypeError (500).
        $overflowId = '99999999999999999999999';
        $this->withSession([CurrentLearner::SESSION_KEY => $learnerA->id])
            ->get("/goals/{$overflowId}/path")
            ->assertNotFound();
        $this->withSession([CurrentLearner::SESSION_KEY => $learnerA->id])
            ->post("/steps/{$overflowId}/complete")
            ->assertNotFound();
    }

    public function test_routes_redirect_to_learner_picker_without_selected_learner(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->for($learner)->create(['status' => GoalStatus::Active]);
        $path = LearningPath::factory()->for($goal)->create(['status' => PathStatus::Active]);
        $step = LearningStep::factory()->for($path, 'path')->create(['status' => StepStatus::Pending]);

        $this->get(route('path.show', $goal))
            ->assertRedirect(route('learners.index'));
        $this->post(route('steps.complete', $step))
            ->assertRedirect(route('learners.index'));
    }

    public function test_path_page_handles_null_agreed_outcome_and_missing_path(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->for($learner)->create([
            'raw_input' => 'Learn Laravel APIs',
            'agreed_outcome' => null,
            'status' => GoalStatus::Draft,
        ]);

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee('Learn Laravel APIs')
            ->assertSee('No learning path has been built for this goal yet.');
    }

    public function test_path_page_handles_zero_step_fully_covered_path(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->for($learner)->create([
            'agreed_outcome' => 'Build a REST API in Laravel.',
            'status' => GoalStatus::Active,
        ]);
        LearningPath::factory()->for($goal)->create([
            'total_estimated_minutes' => 0,
            'status' => PathStatus::Active,
        ]);

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee('Your experience already covers this outcome')
            ->assertDontSee('All exercises');
    }

    public function test_next_exercise_has_mission_instructions_criterion_and_form_hooks(): void
    {
        $instructions = ['Define the GET /tasks route.', 'Return two <example> tasks.', 'Send a request and read the JSON.'];
        [$learner, $goal, , $step] = $this->pathWithStep(['instructions' => $instructions]);

        $xpath = $this->pathXPath($learner, $goal);

        foreach (['mission', 'instructions', 'criterion', 'rationale', 'complete-form'] as $hook) {
            $this->assertSame(1, $xpath->query('//*[@id="next-exercise"]//*[@data-step-'.$hook.']')->length, "data-step-{$hook}");
        }
        $this->assertSame($step->title, trim((string) $xpath->evaluate('string(//*[@id="next-exercise"]//h3)')));
        $this->assertStringContainsString($step->exercise, (string) $xpath->evaluate('string(//*[@data-step-mission])'));
        $this->assertStringContainsString($step->rationale, (string) $xpath->evaluate('string(//*[@data-step-rationale])'));
        $this->assertStringContainsString($step->completion_criterion, (string) $xpath->evaluate('string(//*[@data-step-criterion])'));
        $this->assertSame(
            route('steps.complete', $step),
            (string) $xpath->evaluate('string(//form[@data-step-complete-form]/@action)'),
        );

        $items = [];
        foreach ($xpath->query('//ol[@data-step-instructions]/li') as $item) {
            $items[] = trim($item->textContent);
        }
        $this->assertSame($instructions, $items);
    }

    public function test_legacy_step_renders_without_instruction_list(): void
    {
        [$learner, $goal, , $step] = $this->pathWithStep(['instructions' => null]);

        $xpath = $this->pathXPath($learner, $goal);

        $this->assertSame(0, $xpath->query('//*[@data-step-instructions]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-checklist-key]')->length);
        $this->assertSame(0, $xpath->query('//ol[not(li)]')->length, 'No empty list.');
        $this->assertStringContainsString($step->exercise, (string) $xpath->evaluate('string(//*[@id="next-exercise"]//*[@data-step-mission])'));
        $this->assertStringContainsString($step->completion_criterion, (string) $xpath->evaluate('string(//*[@id="next-exercise"]//*[@data-step-criterion])'));
    }

    public function test_checklist_key_uses_learner_path_step_and_digest(): void
    {
        [$learner, $goal, $path, $step] = $this->pathWithStep([
            'instructions' => ['Define the route.', 'Return the tasks.', 'Send a request.'],
        ]);

        $xpath = $this->pathXPath($learner, $goal);

        $this->assertSame(
            "{$learner->id}:{$path->id}:{$step->id}:{$step->instructionsDigest()}",
            (string) $xpath->evaluate('string(//ol[@data-step-instructions]/@data-checklist-key)'),
        );
        $this->assertStringContainsString("'bs-checklist:'", (string) $xpath->evaluate('string(//script)'));
    }

    public function test_done_when_sits_above_mark_complete(): void
    {
        [$learner, $goal] = $this->pathWithStep([]);

        $xpath = $this->pathXPath($learner, $goal);

        $card = $xpath->query('//*[@id="next-exercise"]')->item(0);
        $this->assertNotNull($card);
        $this->assertMatchesRegularExpression('/Done when.*Mark complete/s', $card->textContent);
        $this->assertSame(1, $xpath->query('//*[@data-step-criterion]/following-sibling::*[1][@data-step-complete-form]')->length);
    }

    public function test_completed_steps_collapse_and_upcoming_show_skill_and_minutes(): void
    {
        [$learner, $goal, $path, $next] = $this->pathWithStep(['sort_order' => 2]);
        $done = LearningStep::factory()->for($path, 'path')->create([
            'title' => 'Read a request and its response',
            'status' => StepStatus::Completed,
            'completed_at' => now(),
            'sort_order' => 1,
            'is_optional' => false,
        ]);
        $upcoming = LearningStep::factory()->for($path, 'path')->create([
            'skill_label' => 'PHP Validation',
            'title' => 'Accept a new task',
            'estimated_minutes' => 35,
            'status' => StepStatus::Pending,
            'sort_order' => 3,
            'is_optional' => false,
        ]);

        $xpath = $this->pathXPath($learner, $goal);
        $item = fn (LearningStep $s): string => '//ol[contains(@class, "stepper")]/li[.//*[@id="step-'.$s->id.'"]]';

        $this->assertSame(1, $xpath->query($item($done).'[contains(@class, "is-done")]//details[not(@open)]/summary[contains(., "Read a request and its response")]')->length);
        $this->assertSame(1, $xpath->query($item($next).'[contains(@class, "is-active")]')->length);
        $this->assertSame(0, $xpath->query($item($next).'//details')->length, 'The active step is expanded.');

        // Skill and minutes show without opening anything.
        $header = (string) $xpath->evaluate('string('.$item($upcoming).'//*[contains(@class, "step-header")])');
        $this->assertStringContainsString('PHP Validation', $header);
        $this->assertStringContainsString('35 minutes', $header);
        $this->assertSame(0, $xpath->query($item($upcoming).'//details//*[contains(@class, "step-header")]')->length);
        $this->assertSame(1, $xpath->query($item($upcoming).'//form[@action="'.route('steps.complete', $upcoming).'"]')->length);
    }

    public function test_optional_exercises_stay_actionable_after_required_done(): void
    {
        [$learner, $goal, $path, $required] = $this->pathWithStep([]);
        $optional = LearningStep::factory()->for($path, 'path')->create([
            'title' => 'Extra practice',
            'instructions' => ['Try a second route.', 'Return an empty list.', 'Check the status.'],
            'status' => StepStatus::Pending,
            'sort_order' => 2,
            'is_optional' => true,
        ]);

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->post(route('steps.complete', $required))
            ->assertRedirect(route('path.show', $goal));

        $xpath = $this->pathXPath($learner, $goal);
        $open = '//li[contains(@class, "stepper-item")]//article[@id="step-'.$optional->id.'"]//details[@open]';
        $this->assertSame(1, $xpath->query($open.'//form[@action="'.route('steps.complete', $optional).'"]')->length);
        $this->assertSame(3, $xpath->query($open.'//ol/li')->length);
        $this->assertSame(0, $xpath->query('//*[@id="next-exercise"]')->length);

        // The bar is full because the required work is done, and says so in required steps.
        $this->assertSame(['1', '1', '1 of 1 done'], $this->progressBar($xpath));
        $this->assertStringContainsString('1 of 2 steps completed', (string) $xpath->evaluate('string(//*[contains(@class, "path-meta")])'));

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->post(route('steps.complete', $optional))
            ->assertRedirect(route('path.show', $goal));
        $this->assertSame(StepStatus::Completed, $optional->fresh()->status);
    }

    public function test_preview_shows_old_and_new_instructions_for_a_revised_step(): void
    {
        $this->seed(LearnerSeeder::class);
        $learner = Learner::query()->where('slug', 'django-api-builder')->firstOrFail();
        $this->post(route('learners.switch', $learner));
        $this->post(route('goals.store-description'), ['description' => 'Build a Laravel API that lists tasks and accepts a new task.']);
        $goal = $learner->goals()->sole();
        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));
        $path = $goal->paths()->sole();
        $steps = $path->steps()->orderBy('sort_order')->get();
        $changed = $steps->firstOrFail();
        $old = $changed->instructionList();
        $this->assertNotEmpty($old);
        $new = ['Open the <routes> file.', 'Add the tasks route.', 'Call it and read the response.'];

        FakeLlmClient::bind()->willPersonalize(FakeLlmClient::steps(...$steps->map(
            fn (LearningStep $s): PlannedStep => new PlannedStep(
                $s->outcome_key, $s->skill_label, $s->title, $s->exercise, $s->rationale,
                $s->estimated_minutes, $s->completion_criterion, $s->goal_requirement_id, (bool) $s->is_optional,
                $s->id === $changed->id ? $new : $s->instructionList(),
            ),
        )->all()));

        $preview = route('revision.preview', ['goal' => $goal, 'source' => 'retry']);
        $xpath = $this->xpath((string) $this->get($preview)->assertOk()->getContent());

        $lines = function (string $hook) use (&$xpath): array {
            $found = [];
            foreach ($xpath->query('//li[contains(@class, "diff-revised")]//*[@'.$hook.']/ol/li') as $item) {
                $found[] = trim($item->textContent);
            }

            return $found;
        };
        $this->assertSame($old, $lines('data-instructions-old'));
        $this->assertSame($new, $lines('data-instructions-new'));

        // A legacy step has no old list, and no empty one is drawn.
        $changed->update(['instructions' => null]);
        $xpath = $this->xpath((string) $this->get($preview)->assertOk()->getContent());
        $this->assertSame([], $lines('data-instructions-old'));
        $this->assertSame($new, $lines('data-instructions-new'));
        $this->assertSame(0, $xpath->query('//ol[not(li)]')->length);
        $this->assertStringContainsString(
            'No step-by-step instructions.',
            (string) $xpath->evaluate('string(//*[@data-instructions-old])'),
        );
    }

    public function test_progress_bar_counts_required_steps_and_all_exercises_are_listed_apart(): void
    {
        [$learner, $goal, $path] = $this->pathWithStep([]);
        LearningStep::factory()->for($path, 'path')->create([
            'status' => StepStatus::Completed,
            'completed_at' => now(),
            'sort_order' => 2,
            'is_optional' => true,
        ]);

        $xpath = $this->pathXPath($learner, $goal);

        $this->assertSame(['0', '1', '0 of 1 done'], $this->progressBar($xpath));
        $this->assertStringContainsString('1 of 2 steps completed', (string) $xpath->evaluate('string(//*[contains(@class, "path-meta")])'));
    }

    public function test_progress_bar_counts_every_step_when_all_are_optional(): void
    {
        [$learner, $goal, $path] = $this->pathWithStep(['is_optional' => true]);
        LearningStep::factory()->for($path, 'path')->create([
            'status' => StepStatus::Completed,
            'completed_at' => now(),
            'sort_order' => 2,
            'is_optional' => true,
        ]);

        $this->assertSame(['1', '2', '1 of 2 done'], $this->progressBar($this->pathXPath($learner, $goal)));
    }

    public function test_progress_bar_counts_a_skipped_required_step_as_resolved(): void
    {
        [$learner, $goal, $path] = $this->pathWithStep([]);
        foreach ([StepStatus::Skipped, StepStatus::Completed] as $index => $status) {
            LearningStep::factory()->for($path, 'path')->create([
                'status' => $status,
                'completed_at' => $status === StepStatus::Completed ? now() : null,
                'sort_order' => $index + 2,
                'is_optional' => false,
            ]);
        }

        $xpath = $this->pathXPath($learner, $goal);

        $this->assertSame(['2', '3', '2 of 3 done'], $this->progressBar($xpath));
        $this->assertStringContainsString('1 of 3 steps completed', (string) $xpath->evaluate('string(//*[contains(@class, "path-meta")])'));
    }

    public function test_progress_bar_is_full_for_a_finished_path_of_optional_steps(): void
    {
        [$learner, $goal, $path] = $this->pathWithStep(['is_optional' => true, 'status' => StepStatus::Skipped]);
        LearningStep::factory()->for($path, 'path')->create([
            'status' => StepStatus::Completed,
            'completed_at' => now(),
            'sort_order' => 2,
            'is_optional' => true,
        ]);

        $this->assertSame(['2', '2', '2 of 2 done'], $this->progressBar($this->pathXPath($learner, $goal)));
    }

    /**
     * @return array{string, string, string} value, maximum and visible label of the progress bar
     */
    private function progressBar(DOMXPath $xpath): array
    {
        $bar = '//*[@role="progressbar"][.//strong]';

        return [
            (string) $xpath->evaluate('string('.$bar.'/@aria-valuenow)'),
            (string) $xpath->evaluate('string('.$bar.'/@aria-valuemax)'),
            trim((string) $xpath->evaluate('string('.$bar.'//strong)')),
        ];
    }

    /**
     * A selected learner's path with one pending required step.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{Learner, Goal, LearningPath, LearningStep}
     */
    private function pathWithStep(array $attributes): array
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->for($learner)->create([
            'agreed_outcome' => 'Build a Laravel API that lists tasks.',
            'status' => GoalStatus::Active,
        ]);
        $path = LearningPath::factory()->for($goal)->create(['status' => PathStatus::Active]);
        $step = LearningStep::factory()->for($path, 'path')->create($attributes + [
            'title' => 'Build GET /tasks',
            'exercise' => 'Create GET /tasks in Laravel.',
            'rationale' => 'Unlocks listing records.',
            'completion_criterion' => 'A request returns two example tasks as JSON.',
            'status' => StepStatus::Pending,
            'sort_order' => 1,
            'is_optional' => false,
        ]);

        return [$learner, $goal, $path, $step];
    }

    private function pathXPath(Learner $learner, Goal $goal): DOMXPath
    {
        $page = $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk();

        return $this->xpath((string) $page->getContent());
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8">'.$html);

        return new DOMXPath($document);
    }
}
