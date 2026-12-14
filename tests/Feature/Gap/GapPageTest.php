<?php

declare(strict_types=1);

namespace Tests\Feature\Gap;

use App\Data\CvExtractionResult;
use App\Data\GapItem;
use App\Data\GapReport;
use App\Data\GoalContext;
use App\Data\GoalInterpretationResult;
use App\Data\LearnerContext;
use App\Data\PersonalizedPathResult;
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
use App\Models\LearningStep;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Services\Gap\GapEditService;
use App\Services\Gap\GapService;
use App\Services\Goals\GoalService;
use App\Services\Llm\LlmClientInterface;
use App\Services\Llm\LlmUnavailableException;
use App\Services\Path\PathGenerationService;
use App\Services\Path\ProgressService;
use App\Support\CurrentLearner;
use Database\Seeders\LearnerSeeder;
use Database\Seeders\SkillCatalogSeeder;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GapPageTest extends TestCase
{
    use RefreshDatabase;

    private const TASK_API = 'Build a Laravel API that lists tasks and accepts a new task.';

    private const STORED_TASK_API = 'Build a Laravel API that lists tasks and accepts a new task, stored in a database.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_learning_target_summary_leads_the_page(): void
    {
        $goal = $this->goalWithEveryState($this->learner());

        $html = (string) $this->get(route('gap.show', $goal))->assertOk()->getContent();

        $summary = $this->textOf($html, 'learning-target-summary');
        $this->assertStringContainsString(self::STORED_TASK_API, $summary);
        // Three in-scope capabilities; Laravel is counted once and the excluded one not at all.
        $items = app(GapService::class)->report($goal)->items;
        $inScope = array_filter($items, fn (GapItem $item): bool => $item->status !== GapStatus::Excluded);
        $this->assertCount(3, $inScope);
        $this->assertStringContainsString('3 capabilities', $summary);
        $this->assertStringContainsString('3 skills', $summary);
        $this->assertLessThan(strpos($summary, '3 capabilities'), strpos($summary, self::STORED_TASK_API));
        $this->assertLessThan(strpos($html, 'id="gap-to-practice"'), strpos($html, 'id="learning-target-summary"'));

        // With create back in scope, its Laravel label does not raise the skill count.
        $this->post(route('gap.restore', [$goal, $this->requirement($goal, 'laravel:create-endpoint')->id]));
        $summary = $this->textOf((string) $this->get(route('gap.show', $goal))->getContent(), 'learning-target-summary');
        $this->assertStringContainsString('4 capabilities', $summary);
        $this->assertStringContainsString('3 skills', $summary);
    }

    public function test_summary_shows_zero_counts_when_every_requirement_is_out_of_scope(): void
    {
        $goal = $this->goalWithEveryState($this->learner());
        foreach ($goal->requirements()->where('gap_status', '!=', GapStatus::Excluded->value)->get() as $requirement) {
            $this->post(route('gap.exclude', [$goal, $requirement->id]));
        }

        $html = (string) $this->get(route('gap.show', $goal))->assertOk()->getContent();

        $summary = $this->textOf($html, 'learning-target-summary');
        $this->assertStringContainsString('0 capabilities', $summary);
        $this->assertStringContainsString('0 skills', $summary);
        $this->assertStringContainsString('id="gap-out-of-scope"', $html);
        $this->assertStringNotContainsString('id="gap-to-practice"', $html);
    }

    public function test_sections_appear_in_order(): void
    {
        $learner = $this->learner();
        $goal = $this->goalWithEveryState($learner);

        $this->get(route('gap.show', $goal))->assertOk()->assertSeeInOrder([
            'id="learning-target-summary"',
            'id="gap-to-practice"',
            'id="gap-needs-clarification"',
            'id="gap-covered"',
            'id="gap-out-of-scope"',
        ], false);

        // A section with no items is left out, heading and all.
        $plain = $this->goalFor($learner, 'Build a Laravel API that lists tasks.');
        $this->post(route('gap.clarify', [$plain, $this->requirementAfterVisit($plain, 'http:request-basics')->id]), ['answer' => 'no']);
        $this->get(route('gap.show', $plain))
            ->assertOk()
            ->assertSee('id="gap-to-practice"', false)
            ->assertDontSee('id="gap-needs-clarification"', false)
            ->assertDontSee('id="gap-covered"', false)
            ->assertDontSee('id="gap-out-of-scope"', false)
            ->assertDontSee('Needs clarification')
            ->assertDontSee('Already covered')
            ->assertDontSee('Out of scope</h2>', false);
    }

    public function test_needs_clarification_keeps_answer_and_skip_controls(): void
    {
        $goal = $this->goalWithEveryState($this->learner());
        $basics = $this->requirement($goal, 'http:request-basics');

        $section = $this->htmlOf((string) $this->get(route('gap.show', $goal))->getContent(), 'gap-needs-clarification');

        $this->assertStringContainsString('id="requirement-'.$basics->id.'"', $section);
        $this->assertStringContainsString(GapService::CLARIFICATION_QUESTION, $section);
        $this->assertStringContainsString('action="'.route('gap.clarify', [$goal, $basics->id]).'"', $section);
        foreach (['yes', 'no', 'skip'] as $answer) {
            $this->assertStringContainsString('name="answer" value="'.$answer.'"', $section);
        }
        $this->assertStringContainsString('action="'.route('gap.exclude', [$goal, $basics->id]).'"', $section);
    }

    public function test_out_of_scope_keeps_restore_and_essential_warning(): void
    {
        $goal = $this->goalWithEveryState($this->learner());
        $create = $this->requirement($goal, 'laravel:create-endpoint');
        $this->assertTrue($create->is_essential);

        $html = (string) $this->get(route('gap.show', $goal))->getContent();
        $section = $this->htmlOf($html, 'gap-out-of-scope');

        $this->assertStringContainsString('id="requirement-'.$create->id.'"', $section);
        $this->assertStringContainsString('action="'.route('gap.restore', [$goal, $create->id]).'"', $section);
        $this->assertStringContainsString('is essential to your outcome', $section);
        $this->assertStringContainsString('action="'.route('gap.narrow', $goal).'"', $section);
        // The warning sits low on the page, so the summary points to it.
        $this->assertStringContainsString('href="#gap-out-of-scope"', $this->htmlOf($html, 'learning-target-summary'));
    }

    public function test_covered_section_shows_evidence(): void
    {
        $goal = $this->goalWithEveryState($this->learner());
        $sql = $this->requirement($goal, 'sql:task-storage');

        $section = $this->htmlOf((string) $this->get(route('gap.show', $goal))->getContent(), 'gap-covered');

        $this->assertStringContainsString('id="requirement-'.$sql->id.'"', $section);
        $this->assertStringContainsString('Wrote reporting queries for a shop', $section);
        $this->assertStringContainsString('Not right? Correct it', $section);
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
            ->assertSee('Leaving it out affects this part of it: “lists tasks”.')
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

    public function test_also_learn_lands_on_the_in_scope_requirement_sharing_the_skill(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, self::TASK_API);
        $this->get(route('gap.show', $goal))->assertOk();
        $list = $this->requirement($goal, 'laravel:list-endpoint');
        $create = $this->requirement($goal, 'laravel:create-endpoint');
        $laravel = $this->skill('Laravel');
        $this->assertSame($laravel->id, $list->skill_id);
        $this->assertSame($laravel->id, $create->skill_id);
        $this->post(route('gap.exclude', [$goal, $create->id]));

        // The edit lands on the earlier, in-scope list requirement: no Restore hint.
        $this->post(route('gap.targets.store', $goal), ['skill_id' => $laravel->id])
            ->assertRedirect(route('gap.show', $goal))
            ->assertSessionHas('status', 'Laravel is now part of this goal.');

        $this->assertSame(RequirementSource::Added, $list->refresh()->source);
        $this->assertSame(GapStatus::NeedsPractice, $list->gap_status);
        $this->assertSame(GapStatus::Excluded, $create->refresh()->gap_status);
    }

    public function test_full_coverage_claim_is_withheld_while_an_essential_requirement_is_excluded(): void
    {
        $learner = $this->learner();
        $this->knows($learner, 'REST API', SkillLevel::WorkIndependently, 'Implemented REST endpoints for a booking app');
        $goal = $this->goalFor($learner, 'Build a Laravel API that lists tasks.');
        $this->get(route('gap.show', $goal))->assertOk();
        $list = $this->requirement($goal, 'laravel:list-endpoint');

        $this->post(route('gap.exclude', [$goal, $list->id]));

        // Only the carried HTTP basics stay in scope, so the gap counts as covered.
        $this->assertTrue(app(GapService::class)->report($goal)->fullyCovered);
        $this->get(route('gap.show', $goal))
            ->assertOk()
            ->assertSee('Laravel is essential to your outcome')
            ->assertDontSee('Your profile already covers this outcome')
            ->assertDontSee('Refine the goal');

        $this->post(route('gap.restore', [$goal, $list->id]));
        $this->get(route('gap.show', $goal))
            ->assertOk()
            ->assertDontSee('is essential to your outcome')
            ->assertDontSee('Your profile already covers this outcome');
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
            ->assertSee('<a class="btn btn-secondary" href="'.route('goals.outcome', $goal).'">Refine the goal</a>', false);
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

        $notice = 'The AI assistant is unavailable. Your text is kept: write the outcome and choose the skills yourself.';
        $anchor = '<a href="'.route('goals.outcome', $goal).'">Edit the outcome and skills</a>';
        $this->get(route('gap.show', $goal))
            ->assertOk()
            ->assertSee($notice)
            ->assertSee($anchor, false);

        // The same goal after Build my path is under way: no notice, no link (q-012).
        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));
        $this->assertSame(GoalStatus::Active, $goal->refresh()->status);
        $this->get(route('gap.show', $goal))
            ->assertOk()
            ->assertDontSee('The AI assistant is unavailable.')
            ->assertDontSee('Edit the outcome and skills');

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
        $this->assertSame(GoalStatus::Active, $goal->refresh()->status);

        // The goal is Active with a path now, so a repeat press previews changes instead of building.
        $this->post(route('path.build', $goal))
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'gap']));

        $this->assertSame(1, LearningPath::query()->where('goal_id', $goal->id)->count());
        $this->assertSame(1, $goal->paths()->where('status', PathStatus::Active)->count());
    }

    /**
     * Another request generates the path, activates the goal and the learner
     * completes every step while this repeat submission recalculates the
     * gap. The repeat must neither add a second path nor reopen the goal.
     */
    public function test_repeat_build_after_the_path_completed_mid_request_changes_nothing(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, self::TASK_API);
        $first = app(PathGenerationService::class)->generate($goal, app(GapService::class)->recalculate($goal));
        $this->assertSame(GoalStatus::Draft, $goal->refresh()->status);

        $interleaved = false;
        GoalRequirement::saved(function () use (&$interleaved, $goal, $first): void {
            if ($interleaved) {
                return;
            }
            $interleaved = true;
            Goal::query()->whereKey($goal->id)->update(['status' => GoalStatus::Active]);
            foreach ($first->steps()->get() as $step) {
                app(ProgressService::class)->complete($step);
            }
        });

        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));

        $this->assertTrue($interleaved, 'The other request never ran.');
        $this->assertSame(GoalStatus::Completed, $goal->refresh()->status);
        $this->assertSame([$first->id], $goal->paths()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
        $this->assertSame(PathStatus::Completed, $first->refresh()->status);
    }

    /**
     * Another request holds the SQLite write lock while this Build my path
     * recalculates the gap. The recalculation backs off and retries once the
     * other request commits, then the path is built as usual.
     */
    public function test_build_my_path_retries_a_recalculation_blocked_by_another_writer(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'gap-build-');
        $default = DB::getDefaultConnection();
        config(['database.connections.gap_overlap' => array_merge(
            (array) config('database.connections.sqlite'),
            ['database' => $file, 'busy_timeout' => 100],
        )]);
        DB::setDefaultConnection('gap_overlap');
        $other = null;

        try {
            $this->artisan('migrate', ['--database' => 'gap_overlap'])->assertSuccessful();
            $this->seed(SkillCatalogSeeder::class);
            $learner = $this->learner();
            $goal = $this->goalFor($learner, self::TASK_API);

            $other = new PDO('sqlite:'.$file);
            $other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $other->setAttribute(PDO::ATTR_TIMEOUT, 1);
            $other->exec('BEGIN DEFERRED TRANSACTION');
            $other->exec("INSERT INTO learners (slug, display_name, created_at, updated_at) VALUES ('other-request', 'Other request', '2026-12-14 09:00:00', '2026-12-14 09:00:00')");

            $committed = false;
            Sleep::fake();
            Sleep::whenFakingSleep(function () use ($other, &$committed): void {
                if (! $committed) {
                    $other->exec('COMMIT');
                    $committed = true;
                }
            });

            $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));

            $this->assertTrue($committed, 'The recalculation never backed off from the lock.');
            $this->assertSame(GoalStatus::Active, $goal->refresh()->status);
            $this->assertSame(1, $goal->paths()->count());
            $this->assertTrue($goal->requirements()->where('capability_key', 'laravel:list-endpoint')->exists());
            $this->assertSame(0, DB::connection('gap_overlap')->transactionLevel());
            $this->assertFalse(DB::connection('gap_overlap')->getPdo()->inTransaction(), 'A SQLite transaction was left open.');
        } finally {
            $other = null;
            DB::purge('gap_overlap');
            DB::setDefaultConnection($default);
            @unlink($file);
        }
    }

    /**
     * Another tab edits the gap while Build my path generates the exercises:
     * it narrows the outcome (the create requirement is deleted) or excludes
     * the create requirement (the row stays). Neither ends up as a step.
     *
     * @return array<string, array{string}>
     */
    public static function gapEditsDuringGeneration(): array
    {
        return [
            'narrowed outcome' => ['narrow'],
            'excluded requirement' => ['exclude'],
            // The outcome page saves without recalculating; its redirect to the gap is not followed yet.
            'saved outcome, redirect not followed' => ['save'],
        ];
    }

    #[DataProvider('gapEditsDuringGeneration')]
    public function test_a_gap_edit_during_generation_never_persists_a_stale_step(string $edit): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, self::TASK_API);
        $this->get(route('gap.show', $goal))->assertOk();
        $create = $this->requirement($goal, 'laravel:create-endpoint');
        $calls = 0;
        $this->app->instance(LlmClientInterface::class, new class(function () use (&$calls, $edit, $goal, $create): void {
            if (++$calls === 1) {
                $edits = app(GapEditService::class);
                match ($edit) {
                    'narrow' => $edits->narrowOutcome($goal->refresh(), 'Build a Laravel API that lists tasks.'),
                    'exclude' => $edits->exclude($create->refresh()),
                    default => app(GoalService::class)->saveDraft($goal->refresh(), 'Build a Laravel API that lists tasks.', null, null),
                };
            }
        }) implements LlmClientInterface
        {

            /** @param \Closure(): void $onPersonalize */
            public function __construct(private readonly \Closure $onPersonalize) {}

            public function extractProfileFromCv(string $cvText, array $catalogSkills): CvExtractionResult
            {
                throw new LlmUnavailableException(LlmFailureReason::Disabled);
            }

            public function interpretGoal(string $rawGoal, array $selectedSkills, array $catalogSkills): GoalInterpretationResult
            {
                throw new LlmUnavailableException(LlmFailureReason::Disabled);
            }

            public function personalizePath(LearnerContext $context, GoalContext $goal, GapReport $gap): PersonalizedPathResult
            {
                ($this->onPersonalize)();

                throw new LlmUnavailableException(LlmFailureReason::Disabled);
            }
        });

        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));

        $this->assertSame(2, $calls, 'The path was not generated again from the edited gap.');
        $path = $goal->paths()->sole();
        $keys = $path->steps()->pluck('outcome_key')->all();
        $this->assertNotEmpty($keys);
        $this->assertNotContains('laravel:create-endpoint', $keys);
        $this->assertSame(0, LearningStep::query()->where('goal_requirement_id', $create->id)->count());
        $this->assertSame(GoalStatus::Active, $goal->refresh()->status);
    }

    public function test_a_gap_that_keeps_changing_returns_the_learner_to_the_gap(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, self::TASK_API);
        $this->get(route('gap.show', $goal))->assertOk();
        $create = $this->requirement($goal, 'laravel:create-endpoint');
        $calls = 0;
        $this->app->instance(LlmClientInterface::class, new class(function () use (&$calls, $create): void {
            // Another tab flips the create requirement during every generation.
            $edits = app(GapEditService::class);
            ++$calls % 2 === 1 ? $edits->exclude($create->refresh()) : $edits->restore($create->refresh());
        }) implements LlmClientInterface
        {

            /** @param \Closure(): void $onPersonalize */
            public function __construct(private readonly \Closure $onPersonalize) {}

            public function extractProfileFromCv(string $cvText, array $catalogSkills): CvExtractionResult
            {
                throw new LlmUnavailableException(LlmFailureReason::Disabled);
            }

            public function interpretGoal(string $rawGoal, array $selectedSkills, array $catalogSkills): GoalInterpretationResult
            {
                throw new LlmUnavailableException(LlmFailureReason::Disabled);
            }

            public function personalizePath(LearnerContext $context, GoalContext $goal, GapReport $gap): PersonalizedPathResult
            {
                ($this->onPersonalize)();

                throw new LlmUnavailableException(LlmFailureReason::Disabled);
            }
        });

        $this->post(route('path.build', $goal))
            ->assertRedirect(route('gap.show', $goal))
            ->assertSessionHas('status', 'Your gap changed while your path was being built. Check it and choose Build my path again.');

        $this->assertSame(2, $calls);
        $this->assertSame(0, $goal->paths()->count());
        $this->assertSame(GoalStatus::Draft, $goal->refresh()->status);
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

    public function test_build_my_path_refuses_to_create_a_zero_step_path_when_all_items_are_excluded(): void
    {
        $learner = $this->learner();
        $goal = $this->goalFor($learner, 'Build a Laravel API that lists tasks.');
        $this->get(route('gap.show', $goal))->assertOk();

        foreach ($goal->requirements()->get() as $requirement) {
            $this->post(route('gap.exclude', [$goal, $requirement->id]));
        }

        $this->post(route('path.build', $goal))
            ->assertRedirect(route('gap.show', $goal))
            ->assertSessionHas('status', 'Every in-scope skill is already covered or out of scope. Add a skill or refine the outcome before building your path.');

        $this->assertSame(0, $goal->paths()->count());
        $this->assertSame(GoalStatus::Draft, $goal->refresh()->status);
    }

    public function test_build_my_path_refuses_to_create_a_zero_step_path_when_outcome_is_fully_covered(): void
    {
        $learner = $this->learner();
        $this->knows($learner, 'Laravel', SkillLevel::WorkIndependently, 'Built a task API in Laravel');
        $this->knows($learner, 'PHP', SkillLevel::WorkIndependently);
        $this->knows($learner, 'REST API', SkillLevel::WorkIndependently, 'Built REST endpoints');
        $goal = $this->goalFor($learner, self::TASK_API);

        $this->post(route('path.build', $goal))
            ->assertRedirect(route('gap.show', $goal))
            ->assertSessionHas('status', 'Every in-scope skill is already covered or out of scope. Add a skill or refine the outcome before building your path.');

        $this->assertSame(0, $goal->paths()->count());
        $this->assertSame(GoalStatus::Draft, $goal->refresh()->status);
    }

    /**
     * A goal with one requirement to practise (list), one uncertain (HTTP
     * basics), one carried over (SQL) and one out of scope (create).
     */
    private function goalWithEveryState(Learner $learner): Goal
    {
        $this->knows($learner, 'REST API', SkillLevel::Unknown);
        $this->knows($learner, 'SQL', SkillLevel::WorkIndependently, 'Wrote reporting queries for a shop');
        $goal = $this->goalFor($learner, self::STORED_TASK_API);
        $create = $this->requirementAfterVisit($goal, 'laravel:create-endpoint');
        $this->post(route('gap.exclude', [$goal, $create->id]));

        return $goal;
    }

    private function requirementAfterVisit(Goal $goal, string $key): GoalRequirement
    {
        $this->get(route('gap.show', $goal))->assertOk();

        return $this->requirement($goal, $key);
    }

    private function htmlOf(string $html, string $id): string
    {
        $document = $this->document($html);
        $element = $document->getElementById($id);
        $this->assertNotNull($element, "No element #{$id}.");

        return (string) $document->saveHTML($element);
    }

    private function textOf(string $html, string $id): string
    {
        $element = $this->document($html)->getElementById($id);
        $this->assertNotNull($element, "No element #{$id}.");

        return (string) preg_replace('/\s+/', ' ', $element->textContent);
    }

    private function document(string $html): DOMDocument
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $document;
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
