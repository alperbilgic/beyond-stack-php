<?php

declare(strict_types=1);

namespace Tests\Feature\Review;

use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Enums\GoalType;
use App\Enums\ProposalStatus;
use App\Enums\SkillIntent;
use App\Models\Goal;
use App\Models\Learner;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Services\Gap\GapService;
use App\Services\Path\PathGenerationService;
use App\Services\Review\ProposalService;
use App\Support\CurrentLearner;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReviewQueueTest extends TestCase
{
    use RefreshDatabase;

    private Learner $learner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
        $this->learner = Learner::factory()->create(['display_name' => 'Fictional Learner']);
    }

    public function test_queue_lists_pending_with_actions(): void
    {
        $pending = $this->propose('Htmx');
        $declined = $this->propose('Zigbee');
        app(ProposalService::class)->decline($declined, 'Too narrow.');

        $this->get(route('review.index'))
            ->assertOk()
            ->assertSee('Htmx')
            ->assertSee('Fictional Learner')
            ->assertSee(route('review.approve', $pending), false)
            ->assertSee(route('review.match', $pending), false)
            ->assertSee(route('review.decline', $pending), false)
            ->assertSee('name="skill_id"', false)
            ->assertSee('>Laravel</option>', false)
            ->assertSee('name="reason"', false)
            ->assertDontSee('Zigbee');
    }

    public function test_review_actions_are_labelled_buttons(): void
    {
        $this->propose('Htmx');

        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8">'.$this->get(route('review.index'))->assertOk()->getContent());
        $xpath = new \DOMXPath($document);
        $card = '//section[contains(concat(" ", @class, " "), " card ") and contains(concat(" ", @class, " "), " proposal ")]';

        foreach (['Approve as a new skill', 'Match', 'Decline'] as $text) {
            $this->assertSame(1.0, $xpath->evaluate("count({$card}//form//button[@type='submit' and normalize-space()='{$text}'])"), $text);
        }
    }

    public function test_review_actions_change_the_proposal(): void
    {
        $approved = $this->propose('Htmx');
        $matched = $this->propose('Laravel framework');
        $declined = $this->propose('Zigbee');

        $this->post(route('review.approve', $approved), $this->shownForm($approved))
            ->assertRedirect(route('review.index'));
        $this->post(route('review.match', $matched), [...$this->shownForm($matched), 'skill_id' => 4])
            ->assertRedirect(route('review.index'));
        $this->post(route('review.decline', $declined), [...$this->shownForm($declined), 'reason' => 'Too narrow.'])
            ->assertRedirect(route('review.index'));

        $this->assertSame(ProposalStatus::Approved, $approved->refresh()->status);
        $this->assertSame(ProposalStatus::Matched, $matched->refresh()->status);
        $this->assertSame(4, $matched->resolved_skill_id);
        $this->assertSame(ProposalStatus::Declined, $declined->refresh()->status);
        $this->assertSame('Too narrow.', $declined->reviewer_reason);
    }

    public function test_decline_requires_a_reason_and_match_requires_a_catalog_skill(): void
    {
        $proposal = $this->propose('Htmx');
        $form = $this->shownForm($proposal);

        $this->post(route('review.decline', $proposal), [...$form, 'reason' => '   '])
            ->assertRedirect(route('review.index'))
            ->assertSessionHasErrors('reason');
        $this->post(route('review.match', $proposal), [...$form, 'skill_id' => ''])
            ->assertRedirect(route('review.index'))
            ->assertSessionHasErrors('skill_id');
        $this->post(route('review.match', $proposal), [...$form, 'skill_id' => 999999])
            ->assertSessionHasErrors('skill_id');

        $this->assertSame(ProposalStatus::Pending, $proposal->refresh()->status);
    }

    public function test_review_actions_require_the_shown_name_and_version(): void
    {
        $proposal = $this->propose('Htmx');

        foreach (['review.approve', 'review.match', 'review.decline'] as $route) {
            $this->post(route($route, $proposal), ['skill_id' => 4, 'reason' => 'No.'])
                ->assertRedirect(route('review.index'))
                ->assertSessionHasErrors(['proposed_name', 'review_version']);
        }

        $this->assertSame(ProposalStatus::Pending, $proposal->refresh()->status);
    }

    public function test_repeated_review_action_shows_a_validation_message(): void
    {
        $proposal = $this->propose('Htmx');
        $form = $this->shownForm($proposal);
        $this->post(route('review.approve', $proposal), $form);
        $skills = Skill::query()->count();

        foreach ([
            ['review.approve', []],
            ['review.match', ['skill_id' => 4]],
            ['review.decline', ['reason' => 'Late.']],
        ] as [$route, $input]) {
            $this->post(route($route, $proposal), [...$form, ...$input])
                ->assertRedirect(route('review.index'))
                ->assertSessionHasErrors('proposal');
        }

        $this->assertSame(ProposalStatus::Approved, $proposal->refresh()->status);
        $this->assertSame($skills, Skill::query()->count());
    }

    public function test_form_from_before_a_reopen_is_rejected_and_a_fresh_one_accepted(): void
    {
        $proposal = $this->propose('Htmx');
        $stale = $this->shownForm($proposal);
        app(ProposalService::class)->decline($proposal, 'Not yet.');
        $this->propose('Htmx');

        $this->assertStaleFormChangesNothing($proposal, $stale);

        $this->post(route('review.approve', $proposal), $this->shownForm($proposal))->assertSessionHasNoErrors();
        $this->assertSame(ProposalStatus::Approved, $proposal->refresh()->status);
    }

    public function test_form_from_before_a_rename_is_rejected_even_when_the_name_is_back(): void
    {
        $proposal = $this->propose('Htmx');
        $stale = $this->shownForm($proposal);

        app(ProposalService::class)->rename($proposal, 'Alpine');
        $this->assertStaleFormChangesNothing($proposal, $stale);

        app(ProposalService::class)->rename($proposal, 'Htmx');
        $this->assertStaleFormChangesNothing($proposal, $stale);
    }

    public function test_learner_sees_status_and_reviewer_reason(): void
    {
        $proposal = $this->propose('Htmx');
        $this->actingAsLearner();

        $this->get(route('proposals.index'))->assertOk()->assertSee('Htmx')->assertSee('Waiting for review');

        app(ProposalService::class)->decline($proposal, 'Covered by HTML already.');

        $this->get(route('proposals.index'))
            ->assertOk()
            ->assertSee('Declined')
            ->assertSee('Covered by HTML already.');
    }

    public function test_declined_item_can_be_renamed_or_removed(): void
    {
        $proposal = $this->propose('Htmx');
        app(ProposalService::class)->decline($proposal, 'Name it better.');
        $this->actingAsLearner();

        $this->get(route('proposals.index'))
            ->assertOk()
            ->assertSee(route('proposals.update', $proposal), false)
            ->assertSee('value="PATCH"', false)
            ->assertSee('value="DELETE"', false);

        $this->patch(route('proposals.update', $proposal), ['name' => 'Htmx library'])
            ->assertRedirect(route('proposals.index'))
            ->assertSessionHasNoErrors();
        $this->assertSame('Htmx library', $proposal->refresh()->proposed_name);
        $this->assertSame('Htmx library', $this->learner->skills()->sole()->custom_name);

        $this->delete(route('proposals.destroy', $proposal))->assertRedirect(route('proposals.index'));
        $this->assertSame(0, SkillProposal::query()->count());
        $this->assertSame(0, $this->learner->skills()->count());
    }

    public function test_declined_name_proposed_again_returns_to_the_queue_without_the_old_reason(): void
    {
        $proposal = $this->propose('Htmx');
        app(ProposalService::class)->decline($proposal, 'Old reason.');
        $this->actingAsLearner();

        $this->post(route('proposals.store'), ['name' => 'htmx', 'intent' => 'target'])
            ->assertRedirect(route('proposals.index'));

        $this->assertSame(1, SkillProposal::query()->count());
        $this->get(route('review.index'))->assertSee('Htmx');
        $this->get(route('proposals.index'))->assertDontSee('Old reason.');
    }

    public function test_rename_rejects_catalog_and_open_names_and_resolved_proposals(): void
    {
        $proposal = $this->propose('Htmx');
        $this->propose('Alpine');
        $this->actingAsLearner();

        foreach (['laravel', 'ALPINE', ''] as $name) {
            $this->patch(route('proposals.update', $proposal), ['name' => $name])
                ->assertRedirect(route('proposals.index'))
                ->assertSessionHasErrors('name');
        }
        $this->assertSame('Htmx', $proposal->refresh()->proposed_name);

        app(ProposalService::class)->approve($proposal);

        $this->patch(route('proposals.update', $proposal), ['name' => 'Other'])
            ->assertRedirect(route('proposals.index'))
            ->assertSessionHasErrors('name');
        $this->delete(route('proposals.destroy', $proposal))
            ->assertRedirect(route('proposals.index'))
            ->assertSessionHasErrors('proposal');
        $this->assertSame(ProposalStatus::Approved, $proposal->refresh()->status);
    }

    public function test_after_approval_learner_is_offered_revision_preview(): void
    {
        $goal = $this->goal('Build live search with Htmx');
        $proposal = $this->propose('Htmx', $goal);
        $gap = app(GapService::class)->recalculate($goal);
        app(PathGenerationService::class)->generate($goal, $gap);
        $link = e(route('revision.preview', ['goal' => $goal, 'source' => 'review']));
        $this->actingAsLearner();

        $this->get(route('proposals.index'))->assertOk()->assertDontSee($link, false);

        $this->post(route('review.approve', $proposal), $this->shownForm($proposal));

        $this->get(route('proposals.index'))
            ->assertOk()
            ->assertSee('Preview path changes')
            ->assertSee($link, false);
    }

    public function test_known_skill_decision_offers_preview_for_every_affected_goal_with_a_path(): void
    {
        $api = 'Build a Laravel API that lists tasks and accepts a new task.';
        $first = $this->goalWithPath($api);
        $second = $this->goalWithPath($api);
        $unaffected = $this->goalWithPath('Write SQL queries that store tasks in a database');
        $draft = $this->goal($api);
        app(GapService::class)->recalculate($draft);
        $known = $this->propose('Laravel framework', null, SkillIntent::Known);
        $this->learner->skills()->where('custom_name', 'Laravel framework')->update(['level' => 'work_independently']);
        $this->actingAsLearner();
        $link = fn (Goal $goal): string => e(route('revision.preview', ['goal' => $goal, 'source' => 'review']));

        $this->get(route('proposals.index'))->assertDontSee($link($first), false);

        app(ProposalService::class)->match($known, Skill::query()->findOrFail(4));

        $this->get(route('proposals.index'))
            ->assertOk()
            ->assertSee($link($first), false)
            ->assertSee($link($second), false)
            ->assertDontSee($link($unaffected), false)
            ->assertDontSee($link($draft), false);
    }

    public function test_known_skill_affects_goals_through_its_name_and_not_through_excluded_requirements(): void
    {
        $basics = $this->goalWithPath('Build a Laravel API that lists tasks and accepts a new task.');
        $custom = $this->goal('Build live search with Htmx');
        $this->propose('Htmx', $custom);
        app(PathGenerationService::class)->generate($custom, app(GapService::class)->recalculate($custom));

        $framework = $this->propose('Django framework', null, SkillIntent::Known);
        app(ProposalService::class)->match($framework, Skill::query()->where('name', 'Django')->sole());
        $htmx = $this->propose('Htmx', null, SkillIntent::Known);
        app(ProposalService::class)->approve($htmx);

        // Django decides only whether the HTTP basics carry over; Htmx names the custom requirement.
        $this->assertSame([$basics->id], $this->affectedGoalIds($framework));
        $this->assertSame([$custom->id], $this->affectedGoalIds($htmx));

        $basics->requirements()->where('capability_key', 'http:request-basics')->update(['gap_status' => GapStatus::Excluded]);

        $this->assertSame([], $this->affectedGoalIds($framework));
    }

    public function test_match_folded_into_a_hidden_catalog_target_still_offers_the_preview(): void
    {
        $outcome = 'Build a Laravel API that lists tasks';
        $php = Skill::query()->where('name', 'PHP')->sole();
        $this->actingAsLearner();
        $this->post(route('goals.store-skills'), ['target_skill_ids' => [$php->id]]);
        $goal = $this->learner->goals()->sole();
        $this->put(route('goals.outcome.update', $goal), ['outcome' => $outcome]);
        $this->post(route('proposals.store'), ['name' => 'PHP language', 'intent' => 'target', 'goal_id' => $goal->id]);
        $proposal = SkillProposal::query()->sole();
        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));
        $pending = $goal->paths()->sole()->steps()->where('skill_label', 'PHP language')->sole();

        $this->post(route('review.match', $proposal), [...$this->shownForm($proposal), 'skill_id' => $php->id])
            ->assertSessionHasNoErrors();

        $link = route('revision.preview', ['goal' => $goal, 'source' => 'review']);
        $this->get(route('proposals.index'))->assertOk()->assertSee(e($link), false);
        $preview = (string) $this->get($link)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="preview" value="([^"]+)"/', $preview, $shown), 'The preview has an apply form.');
        $this->post(route('revision.apply', $goal), ['preview' => $shown[1], 'source' => 'review'])
            ->assertRedirect(route('path.show', $goal));
        $this->assertNull($pending->fresh(), 'The preview removed the merged pending exercise.');
    }

    public function test_form_partial_reads_the_documented_goal_id_argument(): void
    {
        $html = view('proposals._form', ['intent' => SkillIntent::Target, 'goal_id' => 42])->render();

        $this->assertStringContainsString('name="goal_id" value="42"', $html);
    }

    public function test_goal_id_in_another_format_is_rejected_before_any_write(): void
    {
        $goal = $this->goal('Build live search with Htmx');
        $theirs = Goal::factory()->create(['learner_id' => Learner::factory()->create()->id]);
        $this->actingAsLearner();

        foreach (['+'.$goal->id, '+'.$theirs->id, (float) $goal->id, true, 'abc', '0', [$goal->id]] as $goalId) {
            $this->from(route('proposals.index'))
                ->post(route('proposals.store'), ['name' => 'Htmx', 'intent' => 'target', 'goal_id' => $goalId])
                ->assertRedirect(route('proposals.index'))
                ->assertSessionHasErrors('goal_id');
        }

        $this->assertSame(0, SkillProposal::query()->count());
        $this->assertSame(0, $this->learner->skills()->count());
    }

    public function test_other_learners_proposal_is_404(): void
    {
        $other = Learner::factory()->create();
        $theirs = $this->propose('Htmx', null, SkillIntent::Target, $other);
        $this->actingAsLearner();

        $this->patch(route('proposals.update', $theirs), ['name' => 'Mine'])->assertNotFound();
        $this->patch(route('proposals.update', $theirs), ['name' => ''])->assertNotFound();
        $this->delete(route('proposals.destroy', $theirs))->assertNotFound();
        $this->get(route('proposals.index'))->assertDontSee('Htmx');

        $this->assertSame('Htmx', $theirs->refresh()->proposed_name);
    }

    public function test_other_learners_goal_is_404_on_propose(): void
    {
        $theirGoal = Goal::factory()->create(['learner_id' => Learner::factory()->create()->id]);
        $this->actingAsLearner();

        $this->post(route('proposals.store'), ['name' => 'Htmx', 'intent' => 'target', 'goal_id' => $theirGoal->id])
            ->assertNotFound();

        $this->assertSame(0, SkillProposal::query()->count());
    }

    public function test_learner_can_propose_from_the_form(): void
    {
        $goal = $this->goal('Build live search with Htmx');
        $this->actingAsLearner();

        $this->get(route('proposals.index'))
            ->assertOk()
            ->assertSee(route('proposals.store'), false)
            ->assertSee('name="goal_id" value="'.$goal->id.'"', false);

        $this->post(route('proposals.store'), ['name' => 'Htmx', 'intent' => 'target', 'goal_id' => $goal->id])
            ->assertRedirect(route('gap.show', $goal));
        $this->post(route('proposals.store'), ['name' => 'Alpine', 'intent' => 'known'])
            ->assertRedirect(route('proposals.index'));
        $this->post(route('proposals.store'), ['name' => 'Alpine', 'intent' => 'known'])
            ->assertRedirect(route('proposals.index'));

        $this->assertSame(2, SkillProposal::query()->count());
        $this->assertSame(1, $goal->requirements()->count());
    }

    public function test_propose_validates_name_and_intent(): void
    {
        $this->actingAsLearner();

        $this->from(route('proposals.index'))
            ->post(route('proposals.store'), ['name' => str_repeat('a', 101), 'intent' => 'nonsense'])
            ->assertRedirect(route('proposals.index'))
            ->assertSessionHasErrors(['name', 'intent']);

        $this->assertSame(0, SkillProposal::query()->count());
    }

    public function test_existing_catalog_name_redirects_with_suggestion(): void
    {
        $goal = $this->goal('Build a web page');
        $this->actingAsLearner();

        $this->post(route('proposals.store'), ['name' => 'laravel', 'intent' => 'known'])
            ->assertRedirect(route('proposals.index'))
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'Laravel is already in the catalog'));
        $this->post(route('proposals.store'), ['name' => 'Laravel', 'intent' => 'target', 'goal_id' => $goal->id])
            ->assertRedirect(route('gap.show', $goal))
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'Laravel is already in the catalog'));

        $this->assertSame(0, SkillProposal::query()->count());
    }

    public function test_review_needs_no_learner_but_the_proposal_list_does(): void
    {
        $this->get(route('review.index'))->assertOk()->assertDontSee(route('proposals.index'), false);
        $this->get(route('proposals.index'))->assertRedirect(route('learners.index'));

        $this->actingAsLearner();

        $this->get(route('review.index'))->assertSee(route('proposals.index'), false);
    }

    /**
     * The hidden fields of the proposal's approve form, as the queue shows it.
     *
     * @return array{proposed_name: string, review_version: string}
     */
    private function shownForm(SkillProposal $proposal): array
    {
        $page = (string) $this->get(route('review.index'))->assertOk()->getContent();
        $action = preg_quote(route('review.approve', $proposal), '/');
        $pattern = '/action="'.$action.'".*?name="proposed_name" value="([^"]*)".*?name="review_version" value="(\d+)"/s';
        $this->assertSame(1, preg_match($pattern, $page, $shown), 'The queue shows an approve form.');

        return ['proposed_name' => html_entity_decode($shown[1]), 'review_version' => $shown[2]];
    }

    /**
     * @param  array{proposed_name: string, review_version: string}  $form
     */
    private function assertStaleFormChangesNothing(SkillProposal $proposal, array $form): void
    {
        $skills = Skill::query()->count();

        foreach ([
            ['review.approve', []],
            ['review.match', ['skill_id' => 4]],
            ['review.decline', ['reason' => 'No.']],
        ] as [$route, $input]) {
            $this->post(route($route, $proposal), [...$form, ...$input])
                ->assertRedirect(route('review.index'))
                ->assertSessionHasErrors(['proposal' => 'This proposal changed since you opened the queue. The queue is reloaded: check it and decide again.']);
        }

        $this->assertSame(ProposalStatus::Pending, $proposal->refresh()->status);
        $this->assertSame($skills, Skill::query()->count());
    }

    /**
     * @return list<int>
     */
    private function affectedGoalIds(SkillProposal $proposal): array
    {
        return array_map(
            fn (Goal $goal): int => $goal->id,
            app(ProposalService::class)->affectedGoals($proposal->refresh()),
        );
    }

    private function goalWithPath(string $outcome): Goal
    {
        $goal = $this->goal($outcome);
        app(PathGenerationService::class)->generate($goal, app(GapService::class)->recalculate($goal));

        return $goal;
    }

    private function actingAsLearner(): void
    {
        $this->withSession([CurrentLearner::SESSION_KEY => $this->learner->id]);
    }

    private function goal(string $outcome): Goal
    {
        return Goal::factory()->create([
            'learner_id' => $this->learner->id,
            'raw_input' => $outcome,
            'agreed_outcome' => $outcome,
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Draft,
        ]);
    }

    private function propose(string $name, ?Goal $goal = null, SkillIntent $intent = SkillIntent::Target, ?Learner $learner = null): SkillProposal
    {
        $proposal = app(ProposalService::class)->propose($learner ?? $this->learner, $name, $intent, $goal);
        $this->assertInstanceOf(SkillProposal::class, $proposal);

        return $proposal;
    }
}
