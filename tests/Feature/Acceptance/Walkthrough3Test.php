<?php

declare(strict_types=1);

namespace Tests\Feature\Acceptance;

use App\Enums\ProposalStatus;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\LearningStep;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Support\CurrentLearner;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Product walkthrough 3: an unlisted skill as the sole target, its first
 * exercise completed while the proposal is pending, then approval or a match
 * that keeps the credit; a declined proposal stays the learner's to change.
 */
class Walkthrough3Test extends TestCase
{
    use RefreshDatabase;

    private const OUTCOME = 'Build a live search box with Htmx';

    private Learner $learner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
        $this->learner = Learner::factory()->create();
        $this->withSession([CurrentLearner::SESSION_KEY => $this->learner->id]);
    }

    public function test_approval_keeps_one_target_and_completed_credit(): void
    {
        [$goal, $proposal, $step] = $this->completeFirstExerciseWhilePending();

        $this->post(route('review.approve', $proposal), ['proposed_name' => 'Htmx', 'review_version' => 0])
            ->assertRedirect(route('review.index'));

        $skill = Skill::query()->where('name', 'Htmx')->sole();
        $this->assertSame(ProposalStatus::Approved, $proposal->refresh()->status);
        $this->assertOneTargetWithoutClaim($skill);
        $this->assertCreditKeptThroughRevision($goal, $step);
    }

    public function test_match_to_existing_skill_keeps_one_target_and_completed_credit(): void
    {
        [$goal, $proposal, $step] = $this->completeFirstExerciseWhilePending();
        $skill = Skill::query()->where('name', 'JavaScript')->sole();
        $catalogSize = Skill::query()->count();

        $this->post(route('review.match', $proposal), ['proposed_name' => 'Htmx', 'review_version' => 0, 'skill_id' => $skill->id])
            ->assertRedirect(route('review.index'));

        $this->assertSame(ProposalStatus::Matched, $proposal->refresh()->status);
        $this->assertSame($catalogSize, Skill::query()->count());
        $this->assertOneTargetWithoutClaim($skill);
        $this->assertCreditKeptThroughRevision($goal, $step);
    }

    public function test_declined_proposal_shows_the_reason_and_can_be_renamed_or_removed(): void
    {
        $this->post(route('proposals.store'), ['name' => 'Telepathy', 'intent' => 'target']);
        $proposal = SkillProposal::query()->sole();

        $this->post(route('review.decline', $proposal), ['proposed_name' => 'Telepathy', 'review_version' => 0, 'reason' => 'This is not a skill we can practise.'])
            ->assertRedirect(route('review.index'));

        $this->get(route('proposals.index'))
            ->assertOk()
            ->assertSee('Telepathy')
            ->assertSee('Declined')
            ->assertSee('This is not a skill we can practise.');

        $this->patch(route('proposals.update', $proposal), ['name' => 'Active listening'])
            ->assertRedirect(route('proposals.index'));
        $this->get(route('proposals.index'))->assertSee('Active listening')->assertDontSee('Telepathy');

        $this->delete(route('proposals.destroy', $proposal))->assertRedirect(route('proposals.index'));
        $this->assertSame(0, SkillProposal::query()->count());
        $this->assertSame(0, LearnerSkill::query()->count());
    }

    /**
     * @return array{Goal, SkillProposal, LearningStep}
     */
    private function completeFirstExerciseWhilePending(): array
    {
        $this->post(route('goals.store-description'), ['description' => self::OUTCOME]);
        $goal = $this->learner->goals()->sole();
        $this->put(route('goals.outcome.update', $goal), ['outcome' => self::OUTCOME])
            ->assertRedirect(route('gap.show', $goal));

        $this->post(route('proposals.store'), ['name' => 'Htmx', 'intent' => 'target', 'goal_id' => $goal->id])
            ->assertRedirect(route('gap.show', $goal));
        $proposal = SkillProposal::query()->sole();

        $this->get(route('gap.show', $goal))
            ->assertOk()
            ->assertSee('Htmx')
            ->assertSee('This skill has no catalog relationships yet.');
        $this->assertSame(['custom:htmx'], $goal->requirements()->pluck('capability_key')->all(), 'Htmx is the sole target.');

        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));
        $step = $goal->paths()->sole()->steps()->orderBy('sort_order')->firstOrFail();
        $this->post(route('steps.complete', $step))->assertRedirect(route('path.show', $goal));
        $this->assertSame(StepStatus::Completed, $step->refresh()->status);
        $this->assertSame(ProposalStatus::Pending, $proposal->refresh()->status);

        return [$goal, $proposal, $step];
    }

    private function assertOneTargetWithoutClaim(Skill $skill): void
    {
        $row = $this->learner->skills()->sole();
        $this->assertSame($skill->id, $row->skill_id);
        $this->assertSame(SkillIntent::Target, $row->intent);
        $this->assertSame(SkillLevel::Unknown, $row->level);
    }

    private function assertCreditKeptThroughRevision(Goal $goal, LearningStep $step): void
    {
        $completedAt = $step->completed_at?->toDateTimeString();
        $link = route('revision.preview', ['goal' => $goal, 'source' => 'review']);
        $this->get(route('proposals.index'))->assertOk()->assertSee(e($link), false);

        $preview = (string) $this->get($link)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="preview" value="([^"]+)"/', $preview, $shown), 'The preview has an apply form.');
        $this->post(route('revision.apply', $goal), ['preview' => $shown[1], 'source' => 'review'])
            ->assertRedirect(route('path.show', $goal));

        $step->refresh();
        $this->assertSame(StepStatus::Completed, $step->status);
        $this->assertSame($completedAt, $step->completed_at?->toDateTimeString());
        $this->assertSame('custom:htmx', $step->outcome_key);
        $this->assertSame(1, $goal->requirements()->count(), 'Exactly one learning target.');
        $this->assertOneTargetWithoutClaim(Skill::query()->findOrFail($this->learner->skills()->sole()->skill_id));
    }
}
