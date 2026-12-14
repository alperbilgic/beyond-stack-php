<?php

declare(strict_types=1);

namespace Tests\Feature\Path;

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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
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

        $this->assertFalse(Route::has('path.retry'));

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee('Basic path (LLM unavailable)')
            ->assertSee('You can start this basic path now while the LLM is unavailable.')
            ->assertDontSee('Retry personalization')
            ->assertDontSee('retry personalization');

        Route::post('/goals/{goal}/path/retry', fn () => 'retry')->name('path.retry');
        Route::getRoutes()->refreshNameLookups();

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee('Basic path (LLM unavailable)')
            ->assertSee('Retry personalization')
            ->assertSee(route('path.retry', $goal));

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
}
