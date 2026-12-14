<?php

declare(strict_types=1);

namespace Tests\Feature\Shell;

use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Enums\PathStatus;
use App\Enums\RequirementSource;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\LearningPath;
use App\Models\LearningStep;
use App\Models\Skill;
use App\Services\Path\PathRevisionService;
use App\Services\Path\ProgressService;
use App\Support\CurrentLearner;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Fixture rows come from factories made in each test, on top of the seeded
 * catalog. Slug collisions are covered by LearnerServiceTest.
 */
class LearnerSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_home_redirects_to_learner_picker_without_selection(): void
    {
        $this->get('/')->assertRedirect(route('learners.index'));
    }

    public function test_home_redirects_when_selected_learner_no_longer_exists(): void
    {
        $this->withSession(['current_learner_id' => 999])
            ->get('/')
            ->assertRedirect(route('learners.index'));
    }

    public function test_learner_picker_lists_learners(): void
    {
        Learner::factory()->create(['slug' => 'django-api-builder', 'display_name' => 'Django API Builder']);
        Learner::factory()->create(['slug' => 'api-consumer', 'display_name' => 'API Consumer']);

        $this->get(route('learners.index'))
            ->assertOk()
            ->assertSee('Django API Builder')
            ->assertSee('API Consumer');
    }

    public function test_switching_learner_sets_session_and_shows_name(): void
    {
        $builder = Learner::factory()->create([
            'slug' => 'django-api-builder',
            'display_name' => 'Django API Builder',
        ]);

        $this->post(route('learners.switch', $builder))
            ->assertRedirect(route('home'))
            ->assertSessionHas('current_learner_id', $builder->id);

        $this->get('/')
            ->assertOk()
            ->assertSee('Django API Builder')
            ->assertSee('Import a CV');
    }

    public function test_dashboard_shows_profile_goal_and_next_exercise(): void
    {
        $learner = Learner::factory()->create([
            'display_name' => 'Dashboard Learner',
            'experience_summary' => 'Wrote small scripts for a fictional bakery.',
        ]);
        LearnerSkill::factory()->for($learner)->create([
            'skill_id' => null,
            'custom_name' => 'Shell scripting',
        ]);
        $goal = Goal::factory()->for($learner)->create([
            'agreed_outcome' => 'Build a task list API.',
            'status' => GoalStatus::Active,
        ]);
        $path = LearningPath::factory()->for($goal)->create();
        LearningStep::factory()->for($path, 'path')->create([
            'title' => 'Finished intro',
            'status' => StepStatus::Completed,
            'sort_order' => 1,
        ]);
        LearningStep::factory()->for($path, 'path')->create([
            'title' => 'Port a list endpoint',
            'status' => StepStatus::Pending,
            'sort_order' => 2,
        ]);

        $this->post(route('learners.switch', $learner));

        $this->get('/')
            ->assertOk()
            ->assertSee('1 skill in your profile.')
            ->assertSee('Wrote small scripts for a fictional bakery.')
            ->assertSee('Build a task list API.')
            ->assertSee('Port a list endpoint')
            ->assertDontSee('Finished intro')
            ->assertDontSee('Import a CV');
    }

    public function test_dashboard_leads_with_goal_target_skills_and_next_exercise(): void
    {
        $learner = Learner::factory()->create();
        LearnerSkill::factory()->for($learner)->create(['skill_id' => $this->skill('PHP')->id]);
        $goal = $this->goalFor($learner, ['agreed_outcome' => 'Ship a containerised task API.']);
        $this->requirement($goal, RequirementSource::Target, 'Docker');
        $path = LearningPath::factory()->for($goal)->create();
        LearningStep::factory()->for($path, 'path')->create(['title' => 'Write a Dockerfile']);

        $this->dashboardFor($learner)
            ->assertSeeInOrder([
                'Ship a containerised task API.',
                'Docker',
                'Next exercise',
                'Write a Dockerfile',
                '<h2 class="card-title">Profile</h2>',
            ], false)
            ->assertSee(route('path.show', $goal));
    }

    public function test_target_labels_are_the_target_requirements_when_present(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner);
        $this->requirement($goal, RequirementSource::Outcome, 'SQL');
        $this->requirement($goal, RequirementSource::Target, 'Docker');
        $this->requirement($goal, RequirementSource::Target, null, ['custom_skill_name' => 'Event sourcing']);
        $this->requirement($goal, RequirementSource::Target, 'Redis', ['gap_status' => GapStatus::Excluded]);

        $this->dashboardFor($learner)
            ->assertViewHas('targetSkillLabels', ['Docker', 'Event sourcing']);
    }

    public function test_target_labels_fall_back_to_outcome_requirements(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner, ['agreed_outcome' => 'Build a task list API.']);
        $this->requirement($goal, RequirementSource::Outcome, 'Laravel');
        $this->requirement($goal, RequirementSource::Outcome, 'Laravel');
        $this->requirement($goal, RequirementSource::Outcome, 'SQL');
        $this->requirement($goal, RequirementSource::Outcome, 'Redis', ['gap_status' => GapStatus::Excluded]);
        $this->requirement($goal, RequirementSource::Added, 'Docker');

        $this->dashboardFor($learner)
            ->assertViewHas('targetSkillLabels', ['Laravel', 'SQL'])
            ->assertSeeInOrder(['Laravel', 'SQL']);
    }

    public function test_profile_card_shows_count_and_at_most_six_known_skills(): void
    {
        $learner = Learner::factory()->create();
        $known = [
            'Git' => SkillLevel::Unknown,
            'CSS' => SkillLevel::Unknown,
            'SQL' => SkillLevel::FollowExample,
            'PHP' => SkillLevel::WorkIndependently,
            'Java' => SkillLevel::WorkIndependently,
            'Docker' => SkillLevel::GuideOthers,
            'AWS' => SkillLevel::FollowExample,
            'Redis' => SkillLevel::Unknown,
        ];
        foreach ($known as $name => $level) {
            LearnerSkill::factory()->for($learner)->create([
                'skill_id' => $this->skill($name)->id,
                'level' => $level,
            ]);
        }

        $response = $this->dashboardFor($learner)
            ->assertViewHas('topKnownSkillLabels', ['Docker', 'Java', 'PHP', 'AWS', 'SQL', 'CSS'])
            ->assertSee('8 skills in your profile.')
            ->assertSee(route('profile.show'));

        preg_match('#<ul class="known-skills"[^>]*>(.*?)</ul>#s', (string) $response->getContent(), $list);
        $this->assertSame(6, substr_count($list[1] ?? '', '<li class="pill'));
    }

    public function test_known_skill_pills_leave_out_skills_the_learner_wants_to_learn(): void
    {
        $learner = Learner::factory()->create();
        LearnerSkill::factory()->for($learner)->create(['skill_id' => $this->skill('PHP')->id]);
        LearnerSkill::factory()->for($learner)->create([
            'skill_id' => $this->skill('Docker')->id,
            'intent' => SkillIntent::Target,
        ]);

        $this->dashboardFor($learner)->assertViewHas('topKnownSkillLabels', ['PHP']);
    }

    public function test_dashboard_progress_matches_path_page(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner);
        $path = LearningPath::factory()->for($goal)->create();
        $steps = [
            [StepStatus::Completed, false, 10, 1],
            [StepStatus::Pending, false, 20, 2],
            [StepStatus::Pending, false, 25, 3],
            [StepStatus::Pending, true, 15, 4],
            // History left by a revision: no longer part of the path's progress.
            [StepStatus::Completed, false, 40, PathRevisionService::HISTORY_SORT_BASE],
        ];
        foreach ($steps as [$status, $optional, $minutes, $order]) {
            LearningStep::factory()->for($path, 'path')->create([
                'status' => $status,
                'is_optional' => $optional,
                'estimated_minutes' => $minutes,
                'sort_order' => $order,
            ]);
        }
        $summary = app(ProgressService::class)->summary($path);

        $this->dashboardFor($learner)
            ->assertViewHas('progressSummary', $summary)
            ->assertSee('role="progressbar"', false)
            ->assertSee('1 of 3 done')
            ->assertSee('45 min left');
    }

    public function test_dashboard_without_a_goal_offers_to_set_one(): void
    {
        $this->dashboardFor(Learner::factory()->create())
            ->assertViewHas('progressSummary', null)
            ->assertViewHas('targetSkillLabels', [])
            ->assertSee(route('goals.create'))
            ->assertSee('Set a goal')
            ->assertDontSee('role="progressbar"', false);
    }

    public function test_dashboard_draft_goal_without_outcome_links_to_the_outcome(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner, [
            'raw_input' => 'Something with containers',
            'agreed_outcome' => null,
            'status' => GoalStatus::Draft,
        ]);

        $this->dashboardFor($learner)
            ->assertSee('Something with containers')
            ->assertSee('Write the outcome')
            ->assertSee(route('goals.outcome', $goal))
            ->assertDontSee('Review skill gap');
    }

    public function test_dashboard_goal_without_a_path_links_to_the_gap(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner, ['status' => GoalStatus::Draft]);

        $this->dashboardFor($learner)
            ->assertSee('No path yet')
            ->assertSee('href="'.route('gap.show', $goal).'">Review skill gap', false)
            ->assertDontSee('Open path')
            ->assertDontSee('role="progressbar"', false);
    }

    public function test_dashboard_renders_a_path_with_no_steps(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner);
        LearningPath::factory()->for($goal)->create();

        $this->dashboardFor($learner)
            ->assertSee('Every exercise in your path is done.')
            ->assertSee(route('path.show', $goal))
            ->assertDontSee('role="progressbar"', false);
    }

    public function test_dashboard_keeps_completed_path_and_its_link(): void
    {
        Route::get('/goals/{goal}/path', fn () => 'path')->name('path.show');
        Route::getRoutes()->refreshNameLookups();

        $learner = Learner::factory()->create(['display_name' => 'Finisher']);
        $goal = Goal::factory()->for($learner)->create([
            'agreed_outcome' => 'Build a task list API.',
            'status' => GoalStatus::Completed,
        ]);
        $path = LearningPath::factory()->for($goal)->create(['status' => PathStatus::Completed]);
        LearningStep::factory()->for($path, 'path')->create([
            'title' => 'Last exercise',
            'status' => StepStatus::Completed,
            'is_optional' => false,
            'sort_order' => 1,
        ]);
        // PATH Task 2 completes a path while optional exercises are still pending.
        LearningStep::factory()->for($path, 'path')->create([
            'title' => 'Optional: extra practice',
            'status' => StepStatus::Pending,
            'is_optional' => true,
            'sort_order' => 2,
        ]);

        $this->post(route('learners.switch', $learner));

        $this->get('/')
            ->assertOk()
            ->assertSee('Path completed')
            ->assertSee('Every required exercise in your path is done.')
            ->assertSee('1 optional exercise is still open.')
            ->assertDontSee('Optional: extra practice')
            ->assertSee(route('path.show', $goal))
            ->assertSee('Open path')
            ->assertDontSee('No path yet');
    }

    public function test_current_learner_set_accepts_contract_parameter_name(): void
    {
        $learner = Learner::factory()->create();

        app(CurrentLearner::class)->set(l: $learner);

        $this->assertSame($learner->id, session(CurrentLearner::SESSION_KEY));
    }

    public function test_switching_to_unknown_learner_gives_404(): void
    {
        $this->post('/learners/999/switch')->assertNotFound();
    }

    public function test_create_blank_learner(): void
    {
        Learner::factory()->create(['slug' => 'test-learner', 'display_name' => 'Test Learner']);

        $this->post(route('learners.store'), ['display_name' => 'Test Learner'])
            ->assertRedirect(route('home'));

        $created = Learner::query()->latest('id')->firstOrFail();
        $this->assertSame('Test Learner', $created->display_name);
        $this->assertSame('test-learner-2', $created->slug);
        $this->assertSame($created->id, session('current_learner_id'));
        $this->assertSame(2, Learner::query()->where('display_name', 'Test Learner')->count());

        $this->get('/')->assertOk()->assertSee('Test Learner');
    }

    public function test_create_learner_with_empty_name_fails_validation(): void
    {
        $before = Learner::query()->count();

        $this->from(route('learners.index'))
            ->post(route('learners.store'), ['display_name' => '  '])
            ->assertRedirect(route('learners.index'))
            ->assertSessionHasErrors('display_name');

        $this->assertSame($before, Learner::query()->count());
        $this->assertNull(session('current_learner_id'));
    }

    public function test_feature_route_files_are_loaded(): void
    {
        $this->assertTrue(Route::has('learners.index'));
        $this->assertTrue(Route::has('learners.store'));
        $this->assertTrue(Route::has('learners.switch'));
        $this->assertTrue(Route::has('llm.outage'));

        $web = (string) file_get_contents(base_path('routes/web.php'));
        $this->assertStringContainsString("glob(__DIR__.'/web/*.php')", $web);
        $this->assertStringNotContainsString('learners.index', $web);
        $this->assertStringNotContainsString('llm.outage', $web);
        $this->assertStringNotContainsString('learners.php', $web);

        $feature = (string) file_get_contents(base_path('routes/web/learners.php'));
        $this->assertStringContainsString("'learners.index'", $feature);
        $this->assertStringContainsString("'llm.outage'", $feature);
    }

    private function skill(string $name): Skill
    {
        return Skill::query()->where('name', $name)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function goalFor(Learner $learner, array $attributes = []): Goal
    {
        return Goal::factory()->for($learner)->create($attributes + ['status' => GoalStatus::Active]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function requirement(Goal $goal, RequirementSource $source, ?string $skillName, array $attributes = []): void
    {
        GoalRequirement::factory()->for($goal)->create($attributes + [
            'source' => $source,
            'skill_id' => $skillName === null ? null : $this->skill($skillName)->id,
        ]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function dashboardFor(Learner $learner): TestResponse
    {
        return $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])->get('/')->assertOk();
    }
}
