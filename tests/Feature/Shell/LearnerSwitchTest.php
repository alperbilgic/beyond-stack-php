<?php

declare(strict_types=1);

namespace Tests\Feature\Shell;

use App\Enums\GoalStatus;
use App\Enums\PathStatus;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\LearningPath;
use App\Models\LearningStep;
use App\Support\CurrentLearner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The catalog and learner seeders arrive with BASE Task 4, so these tests
 * create the fictional learner with its factory instead of seeding it.
 */
class LearnerSwitchTest extends TestCase
{
    use RefreshDatabase;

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
            'sort_order' => 1,
        ]);

        $this->post(route('learners.switch', $learner));

        $this->get('/')
            ->assertOk()
            ->assertSee('Path completed')
            ->assertSee('Every exercise in your path is done.')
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

    public function test_create_learner_retries_when_slug_is_taken_concurrently(): void
    {
        $raced = false;
        Learner::creating(function (Learner $learner) use (&$raced): void {
            if ($raced) {
                return;
            }
            $raced = true;
            // Another request inserts the same free slug between our check and our insert.
            DB::table('learners')->insert([
                'slug' => $learner->slug,
                'display_name' => 'Race Learner',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->post(route('learners.store'), ['display_name' => 'Race Learner'])
            ->assertRedirect(route('home'));

        $created = Learner::query()->latest('id')->firstOrFail();
        $this->assertSame('race-learner-2', $created->slug);
        $this->assertSame($created->id, session(CurrentLearner::SESSION_KEY));
        $this->assertSame(2, Learner::query()->where('display_name', 'Race Learner')->count());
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
        $this->from(route('learners.index'))
            ->post(route('learners.store'), ['display_name' => '  '])
            ->assertRedirect(route('learners.index'))
            ->assertSessionHasErrors('display_name');

        $this->assertSame(0, Learner::query()->count());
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
}
