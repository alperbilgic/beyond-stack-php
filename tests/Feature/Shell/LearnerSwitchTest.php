<?php

declare(strict_types=1);

namespace Tests\Feature\Shell;

use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Enums\PathGenerationMode;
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
use Closure;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PDOException;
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

    public function test_excluded_explicit_target_does_not_bring_in_outcome_skills(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner);
        $this->requirement($goal, RequirementSource::Target, 'Redis', ['gap_status' => GapStatus::Excluded]);
        $this->requirement($goal, RequirementSource::Outcome, 'SQL');

        $this->dashboardFor($learner)
            ->assertViewHas('targetSkillLabels', [])
            ->assertDontSee('Skills to master');
    }

    public function test_profile_card_previews_a_long_experience_summary(): void
    {
        $learner = Learner::factory()->create([
            'experience_summary' => 'Baked fictional bread. '.str_repeat('Then kneaded more dough. ', 100).'Final chapter.',
        ]);
        LearnerSkill::factory()->for($learner)->create(['skill_id' => $this->skill('PHP')->id]);

        $card = $this->profileCard($this->dashboardFor($learner));

        $this->assertStringContainsString('Baked fictional bread.', $card);
        $this->assertStringNotContainsString('Final chapter.', $card);
        $this->assertLessThan(200, mb_strlen(trim(strip_tags(
            (string) preg_replace('#^.*<p class="muted summary-preview">(.*?)</p>.*$#s', '$1', $card)
        ))));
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
            ->assertSee('8 skills in your profile.');

        $card = $this->profileCard($response);
        $this->assertStringContainsString('href="'.route('profile.show').'"', $card);
        preg_match('#<ul class="known-skills"[^>]*>(.*?)</ul>#s', $card, $list);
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
        $this->step($path, 'kept:done', StepStatus::Completed, 10, 1);
        $this->step($path, 'kept:next', StepStatus::Pending, 20, 2);
        $this->step($path, 'kept:later', StepStatus::Pending, 25, 3);
        $this->step($path, 'kept:extra', StepStatus::Pending, 15, 4, true);
        $this->step($path, 'dropped:done', StepStatus::Completed, 40, 5);
        // A revision without the last step keeps it as history, for credit only.
        $this->revise($path, ['kept:done', 'kept:next', 'kept:later', 'kept:extra']);
        $summary = app(ProgressService::class)->summary($path);

        $this->dashboardFor($learner)
            ->assertViewHas('progressSummary', $summary)
            ->assertSee('role="progressbar"', false)
            ->assertSee('1 of 3 done')
            ->assertSee('45 min left');
    }

    public function test_dashboard_progress_counts_skipped_required_steps_as_resolved(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner);
        $path = LearningPath::factory()->for($goal)->create();
        $this->step($path, 'a', StepStatus::Completed, 10, 1);
        $this->step($path, 'b', StepStatus::Skipped, 20, 2);
        $this->step($path, 'c', StepStatus::Pending, 25, 3);

        $this->dashboardFor($learner)
            ->assertSee('2 of 3 done')
            ->assertSee('25 min left');
    }

    public function test_dashboard_progress_is_full_when_the_rest_is_completed_or_skipped(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner);
        $path = LearningPath::factory()->for($goal)->create();
        $this->step($path, 'a', StepStatus::Completed, 10, 1);
        $this->step($path, 'b', StepStatus::Skipped, 20, 2);

        $this->dashboardFor($learner)
            ->assertSee('2 of 2 done')
            ->assertSee('Path completed');
    }

    public function test_dashboard_reads_one_snapshot_when_a_step_is_completed_meanwhile(): void
    {
        $this->onFileDatabase(function (): void {
            $this->assertTrue(Skill::query()->exists(), 'The file database has the skill catalog.');
            $learner = Learner::factory()->create();
            $goal = $this->goalFor($learner);
            $path = LearningPath::factory()->for($goal)->create();
            $this->step($path, 'a', StepStatus::Completed, 10, 1);
            $this->step($path, 'b', StepStatus::Pending, 20, 2);
            $this->step($path, 'c', StepStatus::Pending, 25, 3);
            $next = LearningStep::on('writer')->where('outcome_key', 'b')->firstOrFail();

            // Another request completes a step right after the dashboard first reads the steps.
            $attempted = false;
            DB::listen(function (QueryExecuted $query) use (&$attempted, $next): void {
                if ($attempted || $query->connectionName !== 'reader' || ! str_starts_with($query->sql, 'select * from "learning_steps"')) {
                    return;
                }
                $attempted = true;
                try {
                    app(ProgressService::class)->complete($next);
                } catch (PDOException $e) {
                    // The open read holds the writer off until the dashboard is done.
                    $this->assertStringContainsString('database is locked', $e->getMessage());
                }
            });

            $this->dashboardFor($learner)
                ->assertSee('1 of 3 done')
                ->assertSee('45 min left')
                ->assertSee($next->title);
            $this->assertTrue($attempted);
        });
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

    /**
     * Runs the scenario on a database file that two connections share, which
     * the in-memory test database cannot do. "reader" is the default one.
     */
    private function onFileDatabase(Closure $scenario): void
    {
        $default = config('database.default');
        $file = (string) tempnam(sys_get_temp_dir(), 'dashboard');
        foreach (['reader', 'writer'] as $name) {
            config(["database.connections.{$name}" => ['database' => $file, 'busy_timeout' => 1] + config('database.connections.sqlite')]);
        }

        try {
            config(['database.default' => 'reader']);
            Artisan::call('migrate', ['--database' => 'reader', '--force' => true]);
            $this->seed(SkillCatalogSeeder::class);
            $scenario();
        } finally {
            config(['database.default' => $default]);
            DB::purge('reader');
            DB::purge('writer');
            unlink($file);
        }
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

    private function step(LearningPath $path, string $key, StepStatus $status, int $minutes, int $order, bool $optional = false): void
    {
        LearningStep::factory()->for($path, 'path')->create([
            'outcome_key' => $key,
            'status' => $status,
            'estimated_minutes' => $minutes,
            'sort_order' => $order,
            'is_optional' => $optional,
        ]);
    }

    /**
     * Applies a revision that keeps only the steps with these outcome keys.
     *
     * @param  list<string>  $keys
     */
    private function revise(LearningPath $path, array $keys): void
    {
        $planned = $path->steps()->get()
            ->whereIn('outcome_key', $keys)
            ->map(fn (LearningStep $step): PlannedStep => new PlannedStep(
                $step->outcome_key,
                $step->skill_label,
                $step->title,
                $step->exercise,
                $step->rationale,
                $step->estimated_minutes,
                $step->completion_criterion,
                null,
                (bool) $step->is_optional,
            ))
            ->values()
            ->all();
        $revisions = app(PathRevisionService::class);
        $candidate = new PersonalizedPathResult($planned, PathGenerationMode::Personalized, null);

        $revisions->apply($path, $revisions->preview($path, $candidate));
    }

    /**
     * @param  TestResponse<Response>  $dashboard
     */
    private function profileCard(TestResponse $dashboard): string
    {
        preg_match('#<h2 class="card-title">Profile</h2>(.*?)</section>#s', (string) $dashboard->getContent(), $card);

        return $card[1] ?? '';
    }

    /**
     * @return TestResponse<Response>
     */
    private function dashboardFor(Learner $learner): TestResponse
    {
        return $this->withSession([CurrentLearner::SESSION_KEY => $learner->id])->get('/')->assertOk();
    }
}
