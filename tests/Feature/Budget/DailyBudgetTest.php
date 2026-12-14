<?php

declare(strict_types=1);

namespace Tests\Feature\Budget;

use App\Enums\GoalStatus;
use App\Enums\PathGenerationMode;
use App\Enums\PathStatus;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\Learner;
use App\Models\LearningPath;
use App\Models\LearningStep;
use App\Services\Budget\DailyBudgetService;
use App\Services\Path\PathRevisionService;
use App\Support\CurrentLearner;
use Carbon\CarbonImmutable;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DailyBudgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_no_budget_shows_full_step(): void
    {
        $today = CarbonImmutable::parse('2026-12-14');
        $this->travelTo($today);

        $learner = Learner::factory()->create([
            'daily_budget_minutes' => null,
            'last_active_on' => $today,
        ]);
        [$goal, $path, $step] = $this->createPathWithSingleStep($learner, estimatedMinutes: 45);

        $focus = app(DailyBudgetService::class)->focusFor($learner, $path, $today);

        $this->assertSame($step->id, $focus->stepId);
        $this->assertSame(1, $focus->part);
        $this->assertSame(1, $focus->parts);
        $this->assertSame(45, $focus->minutes);
        $this->assertFalse($focus->returningAfterGap);
        $this->assertSame(0, $focus->daysAway);

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee($step->title)
            ->assertSee('45 minutes')
            ->assertDontSee('part 1 of');
    }

    public function test_twenty_minute_budget_splits_long_step(): void
    {
        $today = CarbonImmutable::parse('2026-12-14');
        $this->travelTo($today);

        $learner = Learner::factory()->create([
            'daily_budget_minutes' => 20,
            'last_active_on' => $today,
        ]);
        [$goal, $path, $step] = $this->createPathWithSingleStep(
            $learner,
            estimatedMinutes: 45,
            outcome: 'Build a Laravel API that lists tasks and accepts a new task.',
            criterion: 'POST /tasks validates input and returns 201 with the saved task.',
        );

        $focus = app(DailyBudgetService::class)->focusFor($learner, $path, $today);

        $this->assertSame($step->id, $focus->stepId);
        $this->assertSame(1, $focus->part);
        $this->assertSame(3, $focus->parts);
        $this->assertSame(20, $focus->minutes);
        $this->assertFalse($focus->returningAfterGap);

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee("Today's 20-minute focus: part 1 of 3")
            ->assertSee('Build a Laravel API that lists tasks and accepts a new task.')
            ->assertSee('POST /tasks validates input and returns 201 with the saved task.');

        // Display-time split leaves path data and step completion untouched.
        $step->refresh();
        $this->assertSame(45, $step->estimated_minutes);
        $this->assertSame(StepStatus::Pending, $step->status);
    }

    public function test_short_step_not_split(): void
    {
        $today = CarbonImmutable::parse('2026-12-14');
        $this->travelTo($today);

        $learner = Learner::factory()->create([
            'daily_budget_minutes' => 20,
            'last_active_on' => $today,
        ]);
        [$goal, $path, $step] = $this->createPathWithSingleStep($learner, estimatedMinutes: 15);

        $focus = app(DailyBudgetService::class)->focusFor($learner, $path, $today);

        $this->assertSame($step->id, $focus->stepId);
        $this->assertSame(1, $focus->part);
        $this->assertSame(1, $focus->parts);
        $this->assertSame(15, $focus->minutes);

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee($step->title)
            ->assertDontSee('part 1 of');

        // Exact budget match is also not split.
        $step->update(['estimated_minutes' => 20]);
        $exactFocus = app(DailyBudgetService::class)->focusFor($learner, $path, $today);
        $this->assertSame(1, $exactFocus->parts);
        $this->assertSame(20, $exactFocus->minutes);
    }

    public function test_missed_day_keeps_next_exercise_ready(): void
    {
        $today = CarbonImmutable::parse('2026-12-14');
        $this->travelTo($today);

        $learner = Learner::factory()->create([
            'daily_budget_minutes' => 20,
            'last_active_on' => $today->subDays(3),
        ]);
        $goal = Goal::factory()->for($learner)->create([
            'agreed_outcome' => 'Build a Laravel API that lists tasks and accepts a new task.',
            'status' => GoalStatus::Active,
        ]);
        $path = LearningPath::factory()->for($goal)->create([
            'generation_mode' => PathGenerationMode::Personalized,
            'total_estimated_minutes' => 50,
            'status' => PathStatus::Active,
        ]);
        $completedStep = LearningStep::factory()->for($path, 'path')->create([
            'outcome_key' => 'laravel:list-endpoint',
            'title' => 'Port a list endpoint you have written before',
            'estimated_minutes' => 20,
            'status' => StepStatus::Completed,
            'completed_at' => $today->subDays(3),
            'sort_order' => 1,
            'is_optional' => false,
        ]);
        $nextStep = LearningStep::factory()->for($path, 'path')->create([
            'outcome_key' => 'laravel:create-endpoint',
            'title' => 'Accept a new task with POST /tasks',
            'estimated_minutes' => 30,
            'status' => StepStatus::Pending,
            'sort_order' => 2,
            'is_optional' => false,
        ]);

        $focus = app(DailyBudgetService::class)->focusFor($learner, $path, $today);

        $this->assertSame($nextStep->id, $focus->stepId);
        $this->assertTrue($focus->returningAfterGap);
        $this->assertSame(3, $focus->daysAway);
        $this->assertSame(2, $focus->parts);
        $this->assertSame(20, $focus->minutes);

        // Page computes focus before touching last_active_on, so the returning banner renders.
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee('Welcome back: your next exercise is ready')
            ->assertSee($completedStep->title)
            ->assertSee($nextStep->title)
            ->assertSeeText('1 of 2 steps completed')
            ->assertDontSee('streak');

        $this->assertSame(StepStatus::Completed, $completedStep->fresh()->status);
        $this->assertSame(StepStatus::Pending, $nextStep->fresh()->status);
        $this->assertSame($today->toDateString(), $learner->fresh()->last_active_on?->toDateString());

        // Subsequent visit the same day has no gap.
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertDontSee('Welcome back: your next exercise is ready');

        // Active yesterday (1 day ago) is not a missed day.
        $learner->update(['last_active_on' => $today->subDay()]);
        $yesterdayFocus = app(DailyBudgetService::class)->focusFor($learner->fresh(), $path, $today);
        $this->assertFalse($yesterdayFocus->returningAfterGap);
        $this->assertSame(1, $yesterdayFocus->daysAway);
    }

    public function test_focus_and_welcome_back_render_in_the_stepper(): void
    {
        $today = CarbonImmutable::parse('2026-12-14');
        $this->travelTo($today);

        $learner = Learner::factory()->create([
            'daily_budget_minutes' => 20,
            'last_active_on' => $today->subDays(3),
        ]);
        [$goal, , $step] = $this->createPathWithSingleStep($learner, estimatedMinutes: 45);

        $html = (string) $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSeeInOrder([
                'Welcome back: your next exercise is ready',
                'part 1 of 3',
                'id="next-exercise"',
                'class="stepper"',
                'id="step-'.$step->id.'"',
            ], false)
            ->getContent();

        $this->assertMatchesRegularExpression('/<li class="stepper-item is-active">\s*<article[^>]*id="step-'.$step->id.'"/', $html);
        $this->assertSame(45, $step->fresh()->estimated_minutes);
        $this->assertSame(StepStatus::Pending, $step->fresh()->status);
    }

    public function test_budget_update_validates_range(): void
    {
        $today = CarbonImmutable::parse('2026-12-14');
        $this->travelTo($today);

        $learner = Learner::factory()->create([
            'daily_budget_minutes' => null,
            'last_active_on' => null,
        ]);

        // Unselected learner is redirected to learner picker.
        $this->put(route('budget.update'), ['daily_budget_minutes' => 20])
            ->assertRedirect(route('learners.index'));

        // Valid value (20) is accepted and records activity.
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->from(route('home'))
            ->put(route('budget.update'), ['daily_budget_minutes' => 20])
            ->assertRedirect(route('home'))
            ->assertSessionHasNoErrors();

        $learner->refresh();
        $this->assertSame(20, $learner->daily_budget_minutes);
        $this->assertSame($today->toDateString(), $learner->last_active_on?->toDateString());

        // Boundary max (480) is accepted.
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->from(route('home'))
            ->put(route('budget.update'), ['daily_budget_minutes' => 480])
            ->assertRedirect(route('home'))
            ->assertSessionHasNoErrors();
        $this->assertSame(480, $learner->fresh()->daily_budget_minutes);

        // 0, negative, and 481 are rejected without mutating the stored budget.
        foreach ([0, -10, 481] as $invalid) {
            $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
                ->from(route('home'))
                ->put(route('budget.update'), ['daily_budget_minutes' => $invalid])
                ->assertRedirect(route('home'))
                ->assertSessionHasErrors('daily_budget_minutes');
            $this->assertSame(480, $learner->fresh()->daily_budget_minutes);
        }

        // Empty value clears the budget back to null (full pace).
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->from(route('home'))
            ->put(route('budget.update'), ['daily_budget_minutes' => ''])
            ->assertRedirect(route('home'))
            ->assertSessionHasNoErrors();
        $this->assertNull($learner->fresh()->daily_budget_minutes);
    }

    public function test_completing_a_step_updates_last_active_on(): void
    {
        $today = CarbonImmutable::parse('2026-12-14');
        $this->travelTo($today);

        $learner = Learner::factory()->create([
            'daily_budget_minutes' => 20,
            'last_active_on' => $today->subDays(4),
        ]);
        [$goal, $path, $step] = $this->createPathWithSingleStep($learner, estimatedMinutes: 20);

        $this->followingRedirects()
            ->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->post(route('steps.complete', $step))
            ->assertOk();

        $this->assertSame(StepStatus::Completed, $step->fresh()->status);
        $this->assertSame($today->toDateString(), $learner->fresh()->last_active_on?->toDateString());

        // Direct touch updates last_active_on to the provided day.
        $nextDay = $today->addDay();
        app(DailyBudgetService::class)->touch($learner->fresh(), $nextDay);
        $this->assertSame($nextDay->toDateString(), $learner->fresh()->last_active_on?->toDateString());
    }

    public function test_zero_step_basic_path_has_null_focus_step_and_renders(): void
    {
        $today = CarbonImmutable::parse('2026-12-14');
        $this->travelTo($today);

        $learner = Learner::factory()->create([
            'daily_budget_minutes' => 20,
            'last_active_on' => $today->subDays(3),
        ]);
        $goal = Goal::factory()->for($learner)->create([
            'agreed_outcome' => 'Build a REST API in Laravel.',
            'status' => GoalStatus::Active,
        ]);
        $path = LearningPath::factory()->for($goal)->create([
            'generation_mode' => PathGenerationMode::BasicFallback,
            'fallback_reason' => 'disabled',
            'total_estimated_minutes' => 0,
            'status' => PathStatus::Active,
        ]);

        $focus = app(DailyBudgetService::class)->focusFor($learner, $path, $today);

        $this->assertNull($focus->stepId);
        $this->assertSame(0, $focus->part);
        $this->assertSame(0, $focus->parts);
        $this->assertSame(0, $focus->minutes);
        $this->assertTrue($focus->returningAfterGap);
        $this->assertSame(3, $focus->daysAway);

        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])
            ->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee('Your experience already covers this outcome')
            ->assertSee('Daily time budget')
            ->assertDontSee('Welcome back: your next exercise is ready');
    }

    public function test_focus_chooses_from_current_steps_only(): void
    {
        $today = CarbonImmutable::parse('2026-12-14');
        $this->travelTo($today);

        $learner = Learner::factory()->create([
            'daily_budget_minutes' => 20,
            'last_active_on' => $today,
        ]);
        $goal = Goal::factory()->for($learner)->create([
            'agreed_outcome' => 'Build a Laravel API that lists tasks.',
            'status' => GoalStatus::Active,
        ]);
        $path = LearningPath::factory()->for($goal)->create([
            'generation_mode' => PathGenerationMode::Personalized,
            'total_estimated_minutes' => 40,
            'status' => PathStatus::Active,
        ]);

        // History step dropped by an earlier revision must not affect focus.
        LearningStep::factory()->for($path, 'path')->create([
            'outcome_key' => 'sql:task-storage',
            'title' => 'Dropped SQL step',
            'estimated_minutes' => 60,
            'status' => StepStatus::Completed,
            'completed_at' => $today->subDay(),
            'sort_order' => PathRevisionService::HISTORY_SORT_BASE,
            'is_optional' => false,
        ]);
        $currentStep = LearningStep::factory()->for($path, 'path')->create([
            'outcome_key' => 'laravel:list-endpoint',
            'title' => 'Build GET /tasks in Laravel',
            'estimated_minutes' => 40,
            'status' => StepStatus::Pending,
            'sort_order' => 1,
            'is_optional' => false,
        ]);

        $focus = app(DailyBudgetService::class)->focusFor($learner, $path, $today);

        $this->assertSame($currentStep->id, $focus->stepId);
        $this->assertSame(1, $focus->part);
        $this->assertSame(2, $focus->parts);
        $this->assertSame(20, $focus->minutes);
    }

    /**
     * @return array{Goal, LearningPath, LearningStep}
     */
    private function createPathWithSingleStep(
        Learner $learner,
        int $estimatedMinutes,
        string $outcome = 'Build a Laravel API that lists tasks.',
        string $criterion = 'A request returns two example tasks as JSON.',
    ): array {
        $goal = Goal::factory()->for($learner)->create([
            'agreed_outcome' => $outcome,
            'status' => GoalStatus::Active,
        ]);
        $path = LearningPath::factory()->for($goal)->create([
            'generation_mode' => PathGenerationMode::Personalized,
            'total_estimated_minutes' => $estimatedMinutes,
            'status' => PathStatus::Active,
        ]);
        $step = LearningStep::factory()->for($path, 'path')->create([
            'outcome_key' => 'laravel:list-endpoint',
            'skill_label' => 'Laravel',
            'title' => 'Build GET /tasks in Laravel',
            'exercise' => 'Create GET /tasks in Laravel.',
            'rationale' => 'Core endpoint exercise for the agreed outcome.',
            'estimated_minutes' => $estimatedMinutes,
            'completion_criterion' => $criterion,
            'status' => StepStatus::Pending,
            'sort_order' => 1,
            'is_optional' => false,
        ]);

        return [$goal, $path, $step];
    }
}
