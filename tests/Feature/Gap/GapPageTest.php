<?php

declare(strict_types=1);

namespace Tests\Feature\Gap;

use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Enums\LlmFailureReason;
use App\Enums\PathStatus;
use App\Enums\RequirementSource;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\LearningPath;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Services\Gap\GapService;
use App\Support\CurrentLearner;
use Database\Seeders\LearnerSeeder;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GapPageTest extends TestCase
{
    use RefreshDatabase;

    private const TASK_API = 'Build a Laravel API that lists tasks and accepts a new task.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_outcome_shown_above_gap(): void
    {
        $learner = $this->seededLearner('django-api-builder');
        $goal = $this->goalFor($learner, self::TASK_API);

        $response = $this->get(route('gap.show', $goal))->assertOk();
        $html = (string) $response->getContent();

        $outcomeAt = strpos($html, self::TASK_API);
        $firstRequirementAt = strpos($html, 'class="gap-item');
        $this->assertNotFalse($outcomeAt);
        $this->assertNotFalse($firstRequirementAt);
        $this->assertLessThan($firstRequirementAt, $outcomeAt);

        $basics = $this->requirement($goal, 'http:request-basics');
        $list = $this->requirement($goal, 'laravel:list-endpoint');

        // Each requirement: skill, expected performance, reason and status badge.
        $response->assertSee('REST API')
            ->assertSee('Laravel')
            ->assertSee(SkillLevel::FollowExample->label())
            ->assertSee(SkillLevel::WorkIndependently->label())
            ->assertSee($list->reason)
            ->assertSee('Carries over')
            ->assertSee('Needs practice');

        // The carried item shows its evidence and a way to correct it.
        $this->assertSame(GapStatus::CarriesOver, $basics->gap_status);
        $response->assertSee('Built REST endpoints with Django REST framework')
            ->assertSee('Not right? Correct it')
            ->assertSee('action="'.route('gap.clarify', [$goal, $basics->id]).'"', false)
            ->assertSee('action="'.route('gap.known', $goal).'"', false);

        // Build my path is the primary button, below the outcome and the gap.
        $buildAt = strpos($html, 'action="'.route('path.build', $goal).'"');
        $this->assertNotFalse($buildAt);
        $this->assertGreaterThan($firstRequirementAt, $buildAt);
        $this->assertMatchesRegularExpression('/class="btn btn-primary">\s*Build my path\s*</', $html);
    }

    public function test_draft_gap_follows_an_outcome_save(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, 'Build a Laravel API that lists tasks.');
        $this->get(route('gap.show', $goal))->assertOk()->assertDontSee('POST /tasks');

        $this->put(route('goals.outcome.update', $goal), ['outcome' => self::TASK_API])
            ->assertRedirect(route('gap.show', $goal));

        $this->get(route('gap.show', $goal))->assertOk()->assertSee(self::TASK_API);
        $this->assertTrue($goal->requirements()->where('capability_key', 'laravel:create-endpoint')->exists());
    }

    public function test_active_goal_is_reported_without_writing(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, self::TASK_API);
        $this->get(route('gap.show', $goal))->assertOk();
        $goal->update(['status' => GoalStatus::Active, 'agreed_outcome' => 'Build a Laravel API that lists tasks.']);
        $before = GoalRequirement::query()->orderBy('id')->get()->toArray();

        $this->get(route('gap.show', $goal))->assertOk();

        $this->assertSame($before, GoalRequirement::query()->orderBy('id')->get()->toArray());
    }

    public function test_clarifying_question_with_skip(): void
    {
        $learner = $this->learner();
        $this->knows($learner, 'REST API', SkillLevel::Unknown);
        $goal = $this->goalFor($learner, self::TASK_API);

        $this->get(route('gap.show', $goal))->assertOk();
        $basics = $this->requirement($goal, 'http:request-basics');
        $this->assertSame(GapStatus::Uncertain, $basics->gap_status);

        $html = (string) $this->get(route('gap.show', $goal))
            ->assertSee(GapService::CLARIFICATION_QUESTION)
            ->assertSee('Uncertain')
            ->assertSee('Skip: start with an optional introductory exercise')
            ->getContent();
        $this->assertMatchesRegularExpression('/value="yes"[^>]*>\s*Yes\s*</', $html);
        $this->assertMatchesRegularExpression('/value="no"[^>]*>\s*No\s*</', $html);

        $this->post(route('gap.clarify', [$goal, $basics->id]), ['answer' => 'skip'])
            ->assertRedirect(route('gap.show', $goal));
        $this->assertSame(GapService::ANSWER_SKIPPED, $basics->refresh()->clarification_answer);
        $this->assertSame(GapStatus::Uncertain, $basics->gap_status);

        $this->post(route('gap.clarify', [$goal, $basics->id]), ['answer' => 'yes'])
            ->assertRedirect(route('gap.show', $goal));
        $this->assertSame(GapService::ANSWER_YES, $basics->refresh()->clarification_answer);
        $this->assertSame(GapStatus::CarriesOver, $basics->gap_status);

        $this->post(route('gap.clarify', [$goal, $basics->id]), ['answer' => 'no'])
            ->assertRedirect(route('gap.show', $goal));
        $this->assertSame(GapService::ANSWER_NO, $basics->refresh()->clarification_answer);
        $this->assertSame(GapStatus::NeedsPractice, $basics->gap_status);

        $this->post(route('gap.clarify', [$goal, $basics->id]), ['answer' => 'maybe'])
            ->assertSessionHasErrors('answer');
    }

    public function test_excluded_item_hides_its_question_and_skip_reason(): void
    {
        $learner = $this->seededLearner('django-api-builder');
        $goal = $this->goalFor($learner, self::TASK_API);
        $this->get(route('gap.show', $goal))->assertOk();
        $basics = $this->requirement($goal, 'http:request-basics');
        $skipReason = (string) $basics->skip_reason;
        $this->assertNotSame('', $skipReason);

        $this->post(route('gap.exclude', [$goal, $basics->id]))->assertRedirect(route('gap.show', $goal));

        $this->get(route('gap.show', $goal))
            ->assertOk()
            ->assertSee('Out of scope')
            ->assertDontSee($skipReason)
            ->assertDontSee(GapService::CLARIFICATION_QUESTION)
            ->assertSee('action="'.route('gap.restore', [$goal, $basics->id]).'"', false);
    }

    public function test_essential_exclusion_shows_warning_with_choices(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, self::TASK_API);
        $this->get(route('gap.show', $goal))->assertOk();
        $list = $this->requirement($goal, 'laravel:list-endpoint');

        $this->followingRedirects()
            ->post(route('gap.exclude', [$goal, $list->id]))
            ->assertOk()
            ->assertSee('lists tasks')
            ->assertSee('Narrow the outcome')
            ->assertSee('Restore')
            ->assertSee('action="'.route('gap.narrow', $goal).'"', false)
            ->assertSee('action="'.route('gap.restore', [$goal, $list->id]).'"', false);
        $this->assertSame(GapStatus::Excluded, $list->refresh()->gap_status);

        // On a later visit the warning stays, in its general form.
        $this->get(route('gap.show', $goal))
            ->assertOk()
            ->assertSee('is essential to your outcome')
            ->assertSee('Narrow the outcome');

        $this->post(route('gap.restore', [$goal, $list->id]))->assertRedirect(route('gap.show', $goal));
        $this->assertSame(GapStatus::NeedsPractice, $list->refresh()->gap_status);

        $this->post(route('gap.exclude', [$goal, $list->id]));
        $this->post(route('gap.narrow', $goal), ['outcome' => 'Build a Laravel API that accepts a new task.'])
            ->assertRedirect(route('gap.show', $goal));
        $this->assertSame('Build a Laravel API that accepts a new task.', $goal->refresh()->agreed_outcome);

        $this->post(route('gap.narrow', $goal), ['outcome' => ''])->assertSessionHasErrors('outcome');
    }

    public function test_essential_exclusion_without_an_affected_part_shows_a_general_warning(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, 'Write a console script.');
        $requirement = GoalRequirement::factory()->for($goal)->create([
            'skill_id' => null,
            'custom_skill_name' => 'Htmx',
            'capability_key' => 'custom:htmx',
            'source' => RequirementSource::Target,
            'is_essential' => true,
        ]);

        $this->followingRedirects()
            ->post(route('gap.exclude', [$goal, $requirement->id]))
            ->assertOk()
            ->assertSee('Htmx is essential to your outcome')
            ->assertSee('Narrow the outcome')
            ->assertSee('Restore');
    }

    public function test_mark_known_updates_profile_and_gap(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, self::TASK_API);
        $laravel = $this->skill('Laravel');

        $this->post(route('gap.known', $goal), ['skill_id' => $laravel->id, 'level' => SkillLevel::WorkIndependently->value])
            ->assertRedirect(route('gap.show', $goal));

        $known = $learner->skills()->where('skill_id', $laravel->id)->sole();
        $this->assertSame(SkillIntent::Known, $known->intent);
        $this->assertSame(SkillLevel::WorkIndependently, $known->level);
        $this->assertSame(GapStatus::CarriesOver, $this->requirement($goal, 'laravel:list-endpoint')->gap_status);

        $this->post(route('gap.known', $goal), ['skill_id' => $laravel->id, 'level' => 'expert'])
            ->assertSessionHasErrors('level');
    }

    public function test_also_learn_adds_a_target(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, self::TASK_API);
        $testing = $this->skill('Automation Testing');

        $this->followingRedirects()
            ->post(route('gap.targets.store', $goal), ['skill_id' => $testing->id])
            ->assertOk()
            ->assertSee('Automation Testing');

        $added = $this->requirement($goal, 'testing:feature-tests');
        $this->assertSame(RequirementSource::Added, $added->source);
        $this->assertSame(GapStatus::NeedsPractice, $added->gap_status);

        $this->post(route('gap.targets.store', $goal), ['skill_id' => 999999])->assertSessionHasErrors('skill_id');
    }

    public function test_also_learn_on_an_excluded_item_points_to_restore(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, self::TASK_API);
        $this->get(route('gap.show', $goal))->assertOk();
        $list = $this->requirement($goal, 'laravel:list-endpoint');
        $this->post(route('gap.exclude', [$goal, $list->id]));

        $this->post(route('gap.targets.store', $goal), ['skill_id' => $this->skill('Laravel')->id])
            ->assertRedirect(route('gap.show', $goal))
            ->assertSessionHas('status', 'Laravel is already part of this goal but out of scope. Use Restore to bring it back.');

        $this->post(route('gap.targets.store', $goal), ['skill_id' => $this->skill('PHP')->id])
            ->assertSessionHas('status', 'Laravel is already part of this goal but out of scope. Use Restore to bring it back.');
        $this->assertSame(GapStatus::Excluded, $list->refresh()->gap_status);
    }

    public function test_full_coverage_shows_evidence_and_refine_offer(): void
    {
        $learner = $this->learner();
        $this->knows($learner, 'Laravel', SkillLevel::WorkIndependently, 'Built a task tracker API with Laravel');
        $this->knows($learner, 'PHP', SkillLevel::WorkIndependently);
        $this->knows($learner, 'REST API', SkillLevel::WorkIndependently, 'Implemented REST endpoints for a booking app');
        $goal = $this->goalFor($learner, self::TASK_API);

        $this->get(route('gap.show', $goal))
            ->assertOk()
            ->assertSee('Your profile already covers this outcome')
            ->assertSee('Built a task tracker API with Laravel')
            ->assertSee('Refine the goal')
            ->assertSee('href="'.route('goals.outcome', $goal).'"', false);
    }

    public function test_custom_target_shows_no_relationships_notice(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, 'Make a page update without a reload.');
        $proposal = SkillProposal::factory()->create(['learner_id' => $learner->id, 'proposed_name' => 'Htmx']);
        GoalRequirement::factory()->for($goal)->create([
            'skill_id' => null,
            'skill_proposal_id' => $proposal->id,
            'custom_skill_name' => 'Htmx',
            'capability_key' => 'custom:htmx',
            'source' => RequirementSource::Target,
        ]);

        $this->get(route('gap.show', $goal))
            ->assertOk()
            ->assertSee('Htmx')
            ->assertSee('This skill has no catalog relationships yet. Exercises are based on your stated outcome.');
    }

    public function test_llm_fallback_notice_links_to_the_outcome_page(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, 'Build a Laravel API that lists tasks', [
            'fallback_reason' => LlmFailureReason::ForcedOutage->value,
        ]);

        $this->get(route('gap.show', $goal))
            ->assertOk()
            ->assertSee('The AI assistant is unavailable.')
            ->assertSee('<a href="'.route('goals.outcome', $goal).'">', false);

        $plain = $this->goalFor($learner, 'Build a Laravel API that lists tasks');
        $this->get(route('gap.show', $plain))->assertOk()->assertDontSee('The AI assistant is unavailable.');
    }

    public function test_build_my_path_activates_goal_and_redirects(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, self::TASK_API);

        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));

        $this->assertSame(GoalStatus::Active, $goal->refresh()->status);
        $path = $goal->paths()->sole();
        $this->assertSame(PathStatus::Active, $path->status);
        $this->assertGreaterThan(0, $path->steps()->count());
    }

    public function test_build_my_path_twice_creates_one_path(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, self::TASK_API);

        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));
        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));

        $this->assertSame(1, LearningPath::query()->where('goal_id', $goal->id)->count());
        $this->assertSame(1, $goal->paths()->where('status', PathStatus::Active)->count());
    }

    public function test_build_my_path_needs_an_outcome(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, 'Get better at backend work', ['agreed_outcome' => null]);

        $this->get(route('gap.show', $goal))->assertOk()->assertSee('Get better at backend work');
        $this->post(route('path.build', $goal))->assertRedirect(route('goals.outcome', $goal));

        $this->assertSame(0, $goal->paths()->count());
        $this->assertSame(GoalStatus::Draft, $goal->refresh()->status);
    }

    public function test_other_learners_goal_and_requirement_are_404(): void
    {
        $other = Learner::factory()->create();
        $theirs = $this->goalFor($other, self::TASK_API);
        app(GapService::class)->recalculate($theirs);
        $theirRequirement = $this->requirement($theirs, 'laravel:list-endpoint');

        $learner = $this->learner();
        $mine = $this->goalFor($learner, self::TASK_API);
        $this->get(route('gap.show', $mine))->assertOk();
        $before = GoalRequirement::query()->orderBy('id')->get()->toArray();
        $laravel = $this->skill('Laravel');

        $this->get(route('gap.show', $theirs))->assertNotFound();
        $this->post(route('path.build', $theirs))->assertNotFound();
        // Another learner's goal is a 404 even when the input is invalid.
        $this->post(route('gap.known', $theirs), [])->assertNotFound();
        $this->post(route('gap.known', $theirs), ['skill_id' => $laravel->id, 'level' => 'work_independently'])->assertNotFound();
        $this->post(route('gap.targets.store', $theirs), ['skill_id' => $laravel->id])->assertNotFound();
        $this->post(route('gap.narrow', $theirs), ['outcome' => 'x'])->assertNotFound();
        $this->post(route('gap.exclude', [$theirs, $theirRequirement->id]))->assertNotFound();
        $this->post(route('gap.restore', [$theirs, $theirRequirement->id]))->assertNotFound();
        $this->post(route('gap.clarify', [$theirs, $theirRequirement->id]), [])->assertNotFound();

        // Another learner's requirement under my own goal.
        $this->post(route('gap.exclude', [$mine, $theirRequirement->id]))->assertNotFound();
        $this->post(route('gap.restore', [$mine, $theirRequirement->id]))->assertNotFound();
        $this->post(route('gap.clarify', [$mine, $theirRequirement->id]), ['answer' => 'yes'])->assertNotFound();

        $this->get('/goals/99999999999999999999/gap')->assertNotFound();

        $this->assertSame($before, GoalRequirement::query()->orderBy('id')->get()->toArray());
        $this->assertSame(0, LearningPath::query()->count());
        $this->assertSame(0, LearnerSkill::query()->where('learner_id', $learner->id)->count());
        $this->assertSame(GoalStatus::Draft, $theirs->refresh()->status);
    }

    public function test_gap_pages_need_a_selected_learner(): void
    {
        $goal = Goal::factory()->create();

        $this->get(route('gap.show', $goal))->assertRedirect(route('learners.index'));
        $this->post(route('path.build', $goal))->assertRedirect(route('learners.index'));
    }

    private function learner(): Learner
    {
        $learner = Learner::factory()->create();
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id]);

        return $learner;
    }

    private function seededLearner(string $slug): Learner
    {
        $this->seed(LearnerSeeder::class);
        $learner = Learner::query()->where('slug', $slug)->firstOrFail();
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id]);

        return $learner;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function goalFor(Learner $learner, string $outcome, array $attributes = []): Goal
    {
        return Goal::factory()->for($learner)->create([
            'raw_input' => $outcome,
            'agreed_outcome' => $outcome,
            'status' => GoalStatus::Draft,
            ...$attributes,
        ]);
    }

    private function knows(Learner $learner, string $name, SkillLevel $level, ?string $evidence = null): LearnerSkill
    {
        return $learner->skills()->create([
            'skill_id' => $this->skill($name)->id,
            'custom_name' => null,
            'intent' => SkillIntent::Known,
            'level' => $level,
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
