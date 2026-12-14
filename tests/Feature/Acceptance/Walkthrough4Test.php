<?php

declare(strict_types=1);

namespace Tests\Feature\Acceptance;

use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearningStep;
use App\Models\Skill;
use App\Services\Capabilities\CapabilityLibrary;
use App\Support\CurrentLearner;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Product walkthrough 4: correct a proficiency assumption, exclude a
 * goal-only requirement, see the essential-skill warning, and see a fully
 * covered outcome explained by the supporting experience.
 */
class Walkthrough4Test extends TestCase
{
    use RefreshDatabase;

    private const SCRIPT_OUTCOME = 'Write a PHP console script that stores tasks in a relational database.';

    private const TASK_API = 'Build a Laravel API that lists tasks and accepts a new task.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_gap_edits_shape_the_profile_and_the_path(): void
    {
        $learner = $this->selectLearner();
        $php = $this->skill('PHP');
        $learner->skills()->create([
            'skill_id' => $php->id,
            'custom_name' => null,
            'intent' => SkillIntent::Known,
            'level' => SkillLevel::FollowExample,
            'evidence_note' => null,
        ]);

        $this->post(route('goals.store-skills'), ['target_skill_ids' => [$php->id]]);
        $goal = $learner->goals()->sole();
        $this->put(route('goals.outcome.update', $goal), ['outcome' => self::SCRIPT_OUTCOME])
            ->assertRedirect(route('gap.show', $goal));

        $this->get(route('gap.show', $goal))->assertOk()->assertSee('PHP')->assertSee('SQL');
        $phpGeneric = app(CapabilityLibrary::class)->genericFor($php->name)->key;
        $phpKey = $this->requirement($goal, $phpGeneric);
        $sql = $this->requirement($goal, 'sql:task-storage');
        $this->assertSame(GapStatus::NeedsPractice, $phpKey->gap_status);
        $this->assertSame(GapStatus::NeedsPractice, $sql->gap_status);

        // "I already know PHP": the profile takes the confirmed level and the gap follows.
        $this->post(route('gap.known', $goal), ['skill_id' => $php->id, 'level' => SkillLevel::WorkIndependently->value])
            ->assertRedirect(route('gap.show', $goal));
        $known = $learner->skills()->where('skill_id', $php->id)->sole();
        $this->assertSame(SkillLevel::WorkIndependently, $known->level);
        $this->assertSame(SkillIntent::Known, $known->intent);
        $this->assertSame(GapStatus::CarriesOver, $phpKey->refresh()->gap_status);
        $this->get(route('profile.show'))->assertOk()->assertSee('PHP');

        // "Database access is outside this project's scope": the gap changes, the profile does not.
        $profileBefore = $learner->skills()->orderBy('id')->get()->toArray();
        $this->post(route('gap.exclude', [$goal, $sql->id]))->assertRedirect(route('gap.show', $goal));
        $this->assertSame(GapStatus::Excluded, $sql->refresh()->gap_status);
        $this->assertSame($profileBefore, $learner->skills()->orderBy('id')->get()->toArray());
        $this->get(route('gap.show', $goal))->assertOk()->assertSee('Out of scope');

        // "I also want to learn automated testing" gives the path something to practise.
        $this->post(route('gap.targets.store', $goal), ['skill_id' => $this->skill('Automation Testing')->id])
            ->assertRedirect(route('gap.show', $goal));

        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));
        $this->assertSame(GoalStatus::Active, $goal->refresh()->status);

        $steps = $goal->paths()->sole()->steps()->get();
        $this->assertNotEmpty($steps);
        $keys = $steps->map(fn (LearningStep $step): string => $step->outcome_key)->all();
        $this->assertNotContains('sql:task-storage', $keys);
        $this->assertNotContains($phpGeneric, $keys);
        $this->assertContains('testing:feature-tests', $keys);
        foreach ($steps as $step) {
            $this->assertNotSame('PHP', $step->skill_label, 'No step practises PHP.');
        }
        $this->assertSame($profileBefore, $learner->skills()->orderBy('id')->get()->toArray());
    }

    public function test_excluding_an_essential_requirement_warns_with_the_affected_part(): void
    {
        $learner = $this->selectLearner();
        $this->post(route('goals.store-description'), ['description' => self::TASK_API]);
        $goal = $learner->goals()->sole();
        $this->get(route('gap.show', $goal))->assertOk();
        $list = $this->requirement($goal, 'laravel:list-endpoint');

        $this->followingRedirects()
            ->post(route('gap.exclude', [$goal, $list->id]))
            ->assertOk()
            ->assertSee('lists tasks')
            ->assertSee('Narrow the outcome')
            ->assertSee('Restore');

        $this->assertSame(GapStatus::Excluded, $list->refresh()->gap_status);
    }

    public function test_fully_covered_outcome_names_the_supporting_experience(): void
    {
        $learner = $this->selectLearner();
        $this->knows($learner, 'Laravel', 'Built a task tracker API with Laravel');
        $this->knows($learner, 'PHP', null);
        $this->knows($learner, 'REST API', 'Implemented REST endpoints for a booking app');

        $this->post(route('goals.store-description'), ['description' => self::TASK_API]);
        $goal = $learner->goals()->sole();

        $this->get(route('gap.show', $goal))
            ->assertOk()
            ->assertSee('Your profile already covers this outcome')
            ->assertSee('Built a task tracker API with Laravel')
            ->assertSee('Refine the goal');
    }

    private function selectLearner(): Learner
    {
        $learner = Learner::factory()->create();
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id]);

        return $learner;
    }

    private function knows(Learner $learner, string $name, ?string $evidence): void
    {
        $learner->skills()->create([
            'skill_id' => $this->skill($name)->id,
            'custom_name' => null,
            'intent' => SkillIntent::Known,
            'level' => SkillLevel::WorkIndependently,
            'evidence_note' => $evidence,
        ]);
    }

    private function skill(string $name): Skill
    {
        return Skill::query()->where('name', $name)->firstOrFail();
    }

    private function requirement(Goal $goal, string $key): GoalRequirement
    {
        return $goal->requirements()->where('capability_key', $key)->sole();
    }
}
