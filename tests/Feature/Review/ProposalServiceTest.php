<?php

declare(strict_types=1);

namespace Tests\Feature\Review;

use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Enums\GoalType;
use App\Enums\ProposalStatus;
use App\Enums\RequirementSource;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\LearningStep;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Services\Capabilities\CapabilityLibrary;
use App\Services\Gap\GapService;
use App\Services\Path\PathGenerationService;
use App\Services\Path\PathRevisionService;
use App\Services\Path\ProgressService;
use App\Services\Review\ProposalService;
use Database\Seeders\SkillCatalogSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class ProposalServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_propose_target_is_usable_immediately(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->create([
            'learner_id' => $learner->id,
            'raw_input' => 'Build live search with Htmx',
            'agreed_outcome' => 'Build live search with Htmx',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Draft,
        ]);

        $result = $this->service()->propose($learner, 'Htmx', SkillIntent::Target, $goal);

        $this->assertInstanceOf(SkillProposal::class, $result);
        $this->assertSame($learner->id, $result->learner_id);
        $this->assertSame('Htmx', $result->proposed_name);
        $this->assertSame(SkillIntent::Target, $result->intent);
        $this->assertSame(ProposalStatus::Pending, $result->status);
        $this->assertNull($result->resolved_skill_id);
        $this->assertNull($result->reviewer_reason);

        $learnerSkill = LearnerSkill::query()
            ->where('learner_id', $learner->id)
            ->firstOrFail();

        $this->assertNull($learnerSkill->skill_id);
        $this->assertSame('Htmx', $learnerSkill->custom_name);
        $this->assertSame(SkillLevel::Unknown, $learnerSkill->level);
        $this->assertSame(SkillIntent::Target, $learnerSkill->intent);

        $requirement = GoalRequirement::query()
            ->where('goal_id', $goal->id)
            ->firstOrFail();

        $this->assertNull($requirement->skill_id);
        $this->assertSame($result->id, $requirement->skill_proposal_id);
        $this->assertSame('Htmx', $requirement->custom_skill_name);
        $this->assertSame('custom:htmx', $requirement->capability_key);
        $this->assertSame(RequirementSource::Target, $requirement->source);
        $this->assertSame(GapStatus::NeedsPractice, $requirement->gap_status);
        $this->assertTrue($requirement->is_essential);
    }

    public function test_propose_existing_catalog_name_returns_skill(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->create([
            'learner_id' => $learner->id,
            'raw_input' => 'Laravel',
            'agreed_outcome' => 'Build a Laravel app',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Draft,
        ]);

        $result = $this->service()->propose($learner, 'laravel', SkillIntent::Target, $goal);

        $this->assertInstanceOf(Skill::class, $result);
        $this->assertSame(4, $result->id);
        $this->assertSame('Laravel', $result->name);
        $this->assertSame(0, SkillProposal::query()->count());
        $this->assertSame(0, LearnerSkill::query()->count());
        $this->assertSame(0, GoalRequirement::query()->count());
    }

    public function test_approve_creates_catalog_skill_and_relinks_once(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->create([
            'learner_id' => $learner->id,
            'raw_input' => 'Build live search with Htmx',
            'agreed_outcome' => 'Build live search with Htmx',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Active,
        ]);

        $proposal = $this->service()->propose($learner, 'Htmx', SkillIntent::Target, $goal);
        $this->assertInstanceOf(SkillProposal::class, $proposal);

        $gap = app(GapService::class)->recalculate($goal);
        $path = app(PathGenerationService::class)->generate($goal, $gap);
        $step = $path->steps()->firstOrFail();
        $this->assertSame('custom:htmx', $step->outcome_key);

        app(ProgressService::class)->complete($step);
        $completedAt = $step->refresh()->completed_at;
        $this->assertSame(StepStatus::Completed, $step->status);

        $skill = $this->service()->approve($proposal);

        $this->assertTrue($skill->is_catalog);
        $this->assertGreaterThan(1336, $skill->id);
        $this->assertSame('Htmx', $skill->name);

        $proposal->refresh();
        $this->assertSame(ProposalStatus::Approved, $proposal->status);
        $this->assertSame($skill->id, $proposal->resolved_skill_id);
        $this->assertNull($proposal->reviewer_reason);

        $targetSkills = LearnerSkill::query()
            ->where('learner_id', $learner->id)
            ->where('intent', SkillIntent::Target->value)
            ->get();
        $this->assertCount(1, $targetSkills);
        $this->assertSame($skill->id, $targetSkills->first()->skill_id);
        $this->assertNull($targetSkills->first()->custom_name);
        $this->assertSame(SkillLevel::Unknown, $targetSkills->first()->level);

        $requirement = GoalRequirement::query()
            ->where('skill_proposal_id', $proposal->id)
            ->firstOrFail();
        $this->assertSame($skill->id, $requirement->skill_id);
        $this->assertNull($requirement->custom_skill_name);
        $this->assertSame('custom:htmx', $requirement->capability_key);

        $step->refresh();
        $this->assertSame(StepStatus::Completed, $step->status);
        $this->assertSame($completedAt?->toIso8601String(), $step->completed_at?->toIso8601String());
        $this->assertSame('custom:htmx', $step->outcome_key);
        $this->assertSame($requirement->id, $step->goal_requirement_id);
        $this->assertSame($skill->id, $step->requirement?->skill_id);

        // Previewing a path revision after approval retains the completed step's credit.
        $recalculatedGap = app(GapService::class)->recalculate($goal);
        $candidate = app(PathGenerationService::class)->candidate($goal, $recalculatedGap);
        $preview = app(PathRevisionService::class)->preview($path, $candidate);
        $this->assertContains($step->id, $preview->retainedCompletedStepIds);
    }

    public function test_match_links_existing_without_duplicate(): void
    {
        $learner = Learner::factory()->create();
        $laravel = Skill::query()->findOrFail(4);
        $goal = Goal::factory()->create([
            'learner_id' => $learner->id,
            'raw_input' => 'Build a small dashboard with Laravel',
            'agreed_outcome' => 'Build a small dashboard with Laravel',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Active,
        ]);

        // Learner already targets Laravel.
        LearnerSkill::query()->create([
            'learner_id' => $learner->id,
            'skill_id' => $laravel->id,
            'custom_name' => null,
            'level' => SkillLevel::Unknown,
            'intent' => SkillIntent::Target,
            'evidence_note' => null,
        ]);
        $laravelCapability = app(CapabilityLibrary::class)->genericFor($laravel->name);
        GoalRequirement::query()->create([
            'goal_id' => $goal->id,
            'skill_id' => $laravel->id,
            'skill_proposal_id' => null,
            'custom_skill_name' => null,
            'capability_key' => $laravelCapability->key,
            'source' => RequirementSource::Target,
            'required_level' => $laravelCapability->requiredLevel,
            'reason' => $laravelCapability->reason,
            'gap_status' => GapStatus::NeedsPractice,
            'is_essential' => $laravelCapability->essential,
        ]);

        // Learner also proposes "Laravel framework" and completes its step.
        $proposal = $this->service()->propose($learner, 'Laravel framework', SkillIntent::Target, $goal);
        $this->assertInstanceOf(SkillProposal::class, $proposal);

        $gap = app(GapService::class)->recalculate($goal);
        $path = app(PathGenerationService::class)->generate($goal, $gap);
        $proposalStep = $path->steps()
            ->where('outcome_key', 'custom:laravel-framework')
            ->firstOrFail();

        app(ProgressService::class)->complete($proposalStep);
        $completedAt = $proposalStep->refresh()->completed_at;
        $this->assertSame(StepStatus::Completed, $proposalStep->status);

        $this->service()->match($proposal, $laravel);

        $proposal->refresh();
        $this->assertSame(ProposalStatus::Matched, $proposal->status);
        $this->assertSame($laravel->id, $proposal->resolved_skill_id);

        $targetSkills = LearnerSkill::query()
            ->where('learner_id', $learner->id)
            ->where('intent', SkillIntent::Target->value)
            ->get();
        $this->assertCount(1, $targetSkills);
        $this->assertSame($laravel->id, $targetSkills->first()->skill_id);
        $this->assertNull($targetSkills->first()->custom_name);
        $this->assertSame(SkillLevel::Unknown, $targetSkills->first()->level);

        $laravelRequirements = GoalRequirement::query()
            ->where('goal_id', $goal->id)
            ->where('skill_id', $laravel->id)
            ->get();
        $this->assertCount(1, $laravelRequirements);
        $this->assertNull($laravelRequirements->first()->custom_skill_name);
        $this->assertSame(0, GoalRequirement::query()->where('goal_id', $goal->id)->whereNull('skill_id')->count());

        $proposalStep->refresh();
        $this->assertSame(StepStatus::Completed, $proposalStep->status);
        $this->assertSame($completedAt?->toIso8601String(), $proposalStep->completed_at?->toIso8601String());
        $this->assertSame('custom:laravel-framework', $proposalStep->outcome_key);
        $this->assertSame($laravelRequirements->first()->id, $proposalStep->goal_requirement_id);
        $this->assertSame('Laravel', $proposalStep->skill_label);

        // Previewing a path revision after matching retains the completed step's credit.
        $recalculatedGap = app(GapService::class)->recalculate($goal);
        $candidate = app(PathGenerationService::class)->candidate($goal, $recalculatedGap);
        $preview = app(PathRevisionService::class)->preview($path, $candidate);
        $this->assertContains($proposalStep->id, $preview->retainedCompletedStepIds);
    }

    public function test_approve_or_match_twice_is_noop(): void
    {
        $learner = Learner::factory()->create();
        $laravel = Skill::query()->findOrFail(4);

        $approvedProposal = $this->service()->propose($learner, 'Htmx', SkillIntent::Target);
        $this->assertInstanceOf(SkillProposal::class, $approvedProposal);
        $staleApprovedCopy = clone $approvedProposal;

        $skill = $this->service()->approve($approvedProposal);
        $skillCountAfterFirst = Skill::query()->count();
        $learnerSkillCountAfterFirst = LearnerSkill::query()->where('learner_id', $learner->id)->count();

        try {
            $this->service()->approve($staleApprovedCopy);
            $this->fail('Expected DomainException on second approve.');
        } catch (DomainException) {
            // expected
        }

        try {
            $this->service()->match($approvedProposal, $laravel);
            $this->fail('Expected DomainException when matching an already approved proposal.');
        } catch (DomainException) {
            // expected
        }

        $this->assertSame($skillCountAfterFirst, Skill::query()->count());
        $this->assertSame($learnerSkillCountAfterFirst, LearnerSkill::query()->where('learner_id', $learner->id)->count());
        $this->assertSame(ProposalStatus::Approved, $approvedProposal->refresh()->status);
        $this->assertSame($skill->id, $approvedProposal->resolved_skill_id);

        $matchedProposal = $this->service()->propose($learner, 'Laravel framework', SkillIntent::Target);
        $this->assertInstanceOf(SkillProposal::class, $matchedProposal);

        $this->service()->match($matchedProposal, $laravel);
        $learnerSkillCountAfterMatch = LearnerSkill::query()->where('learner_id', $learner->id)->count();

        try {
            $this->service()->match($matchedProposal, $laravel);
            $this->fail('Expected DomainException on second match.');
        } catch (DomainException) {
            // expected
        }

        try {
            $this->service()->approve($matchedProposal);
            $this->fail('Expected DomainException when approving an already matched proposal.');
        } catch (DomainException) {
            // expected
        }

        $this->assertSame($learnerSkillCountAfterMatch, LearnerSkill::query()->where('learner_id', $learner->id)->count());
        $this->assertSame(ProposalStatus::Matched, $matchedProposal->refresh()->status);
        $this->assertSame($laravel->id, $matchedProposal->resolved_skill_id);
    }

    public function test_decline_records_reason_and_keeps_private_item(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->create([
            'learner_id' => $learner->id,
            'raw_input' => 'Use InternalTool',
            'agreed_outcome' => 'Build an internal dashboard with InternalTool',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Draft,
        ]);

        $proposal = $this->service()->propose($learner, 'InternalTool', SkillIntent::Target, $goal);
        $this->assertInstanceOf(SkillProposal::class, $proposal);

        $this->service()->decline($proposal, 'Company-specific tool; not a general catalog skill.');

        $proposal->refresh();
        $this->assertSame(ProposalStatus::Declined, $proposal->status);
        $this->assertSame('Company-specific tool; not a general catalog skill.', $proposal->reviewer_reason);
        $this->assertNull($proposal->resolved_skill_id);

        $learnerSkill = LearnerSkill::query()
            ->where('learner_id', $learner->id)
            ->where('custom_name', 'InternalTool')
            ->first();
        $this->assertNotNull($learnerSkill);
        $this->assertNull($learnerSkill->skill_id);
        $this->assertSame(SkillLevel::Unknown, $learnerSkill->level);

        $requirement = GoalRequirement::query()
            ->where('skill_proposal_id', $proposal->id)
            ->first();
        $this->assertNotNull($requirement);
        $this->assertSame('InternalTool', $requirement->custom_skill_name);
    }

    public function test_rename_and_remove_declined_item(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->create([
            'learner_id' => $learner->id,
            'raw_input' => 'Build a widget with OldTool',
            'agreed_outcome' => 'Build a widget with OldTool',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Active,
        ]);

        $proposal = $this->service()->propose($learner, 'OldTool', SkillIntent::Target, $goal);
        $this->assertInstanceOf(SkillProposal::class, $proposal);

        $gap = app(GapService::class)->recalculate($goal);
        $path = app(PathGenerationService::class)->generate($goal, $gap);
        $step = $path->steps()->firstOrFail();
        app(ProgressService::class)->complete($step);
        $this->assertSame(StepStatus::Completed, $step->refresh()->status);

        $this->service()->decline($proposal, 'Too vague');

        // Rename updates proposal, learner skill, and goal requirement names while keeping outcome key.
        $this->service()->rename($proposal, 'RenamedTool');

        $proposal->refresh();
        $this->assertSame('RenamedTool', $proposal->proposed_name);
        $this->assertSame(ProposalStatus::Declined, $proposal->status);

        $learnerSkill = LearnerSkill::query()->where('learner_id', $learner->id)->firstOrFail();
        $this->assertSame('RenamedTool', $learnerSkill->custom_name);

        $requirement = GoalRequirement::query()->where('skill_proposal_id', $proposal->id)->firstOrFail();
        $this->assertSame('RenamedTool', $requirement->custom_skill_name);
        $this->assertSame('custom:oldtool', $requirement->capability_key);

        // Remove deletes proposal, learner skill, and requirement, but keeps completed steps.
        $this->service()->remove($proposal);

        $this->assertDatabaseMissing('skill_proposals', ['id' => $proposal->id]);
        $this->assertDatabaseMissing('learner_skills', ['id' => $learnerSkill->id]);
        $this->assertDatabaseMissing('goal_requirements', ['id' => $requirement->id]);

        $keptStep = LearningStep::query()->find($step->id);
        $this->assertNotNull($keptStep);
        $this->assertSame(StepStatus::Completed, $keptStep->status);
        $this->assertSame('custom:oldtool', $keptStep->outcome_key);
        $this->assertNull($keptStep->goal_requirement_id);
    }

    public function test_known_proposal_approval_keeps_learner_level(): void
    {
        $learner = Learner::factory()->create();

        $proposal = $this->service()->propose($learner, 'Zig', SkillIntent::Known);
        $this->assertInstanceOf(SkillProposal::class, $proposal);

        $learnerSkill = LearnerSkill::query()
            ->where('learner_id', $learner->id)
            ->where('custom_name', 'Zig')
            ->firstOrFail();
        $learnerSkill->update([
            'level' => SkillLevel::FollowExample,
            'evidence_note' => 'Built a CLI utility in Zig',
        ]);

        $skill = $this->service()->approve($proposal);

        $learnerSkill->refresh();
        $this->assertSame($skill->id, $learnerSkill->skill_id);
        $this->assertNull($learnerSkill->custom_name);
        $this->assertSame(SkillIntent::Known, $learnerSkill->intent);
        $this->assertSame(SkillLevel::FollowExample, $learnerSkill->level);
        $this->assertSame('Built a CLI utility in Zig', $learnerSkill->evidence_note);
    }

    public function test_propose_target_handles_null_agreed_outcome(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->create([
            'learner_id' => $learner->id,
            'raw_input' => 'Htmx',
            'agreed_outcome' => null,
            'goal_type' => GoalType::Stack,
            'status' => GoalStatus::Draft,
        ]);

        $proposal = $this->service()->propose($learner, 'Htmx', SkillIntent::Target, $goal);
        $this->assertInstanceOf(SkillProposal::class, $proposal);

        $requirement = GoalRequirement::query()->where('skill_proposal_id', $proposal->id)->firstOrFail();
        $this->assertSame('custom:htmx', $requirement->capability_key);
        $this->assertSame(RequirementSource::Target, $requirement->source);
    }

    public function test_propose_same_pending_name_does_not_duplicate(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->create([
            'learner_id' => $learner->id,
            'raw_input' => 'Htmx',
            'agreed_outcome' => 'Build live search with Htmx',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Draft,
        ]);

        $first = $this->service()->propose($learner, 'Htmx', SkillIntent::Target, $goal);
        $second = $this->service()->propose($learner, 'htmx', SkillIntent::Target, $goal);

        $this->assertInstanceOf(SkillProposal::class, $first);
        $this->assertInstanceOf(SkillProposal::class, $second);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, SkillProposal::query()->count());
        $this->assertSame(1, LearnerSkill::query()->where('learner_id', $learner->id)->count());
        $this->assertSame(1, GoalRequirement::query()->where('goal_id', $goal->id)->count());
    }

    public function test_decline_requires_reason_and_rejects_resolved_proposal(): void
    {
        $learner = Learner::factory()->create();
        $proposal = $this->service()->propose($learner, 'Htmx', SkillIntent::Target);
        $this->assertInstanceOf(SkillProposal::class, $proposal);

        try {
            $this->service()->decline($proposal, '   ');
            $this->fail('Expected InvalidArgumentException for empty decline reason.');
        } catch (InvalidArgumentException) {
            // expected
        }

        $this->service()->decline($proposal, 'Out of scope');

        try {
            $this->service()->decline($proposal, 'Another reason');
            $this->fail('Expected DomainException when declining an already declined proposal.');
        } catch (DomainException) {
            // expected
        }

        $this->assertSame('Out of scope', $proposal->refresh()->reviewer_reason);
    }

    public function test_rename_and_remove_reject_resolved_proposals(): void
    {
        $learner = Learner::factory()->create();
        $proposal = $this->service()->propose($learner, 'Htmx', SkillIntent::Target);
        $this->assertInstanceOf(SkillProposal::class, $proposal);

        $this->service()->approve($proposal);

        try {
            $this->service()->rename($proposal, 'HTMX 2');
            $this->fail('Expected DomainException when renaming an approved proposal.');
        } catch (DomainException) {
            // expected
        }

        try {
            $this->service()->remove($proposal);
            $this->fail('Expected DomainException when removing an approved proposal.');
        } catch (DomainException) {
            // expected
        }

        $this->assertDatabaseHas('skill_proposals', [
            'id' => $proposal->id,
            'proposed_name' => 'Htmx',
            'status' => ProposalStatus::Approved->value,
        ]);
    }

    public function test_rename_then_repropose_old_name_keeps_renamed_requirement_and_completed_step(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->create([
            'learner_id' => $learner->id,
            'raw_input' => 'Build interactive widgets with Foo',
            'agreed_outcome' => 'Build interactive widgets with Foo',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Active,
        ]);

        $first = $this->service()->propose($learner, 'Foo', SkillIntent::Target, $goal);
        $this->assertInstanceOf(SkillProposal::class, $first);
        $firstReq = GoalRequirement::query()->where('skill_proposal_id', $first->id)->firstOrFail();
        $this->assertSame('custom:foo', $firstReq->capability_key);

        $gap = app(GapService::class)->recalculate($goal);
        $path = app(PathGenerationService::class)->generate($goal, $gap);
        $step = $path->steps()->where('outcome_key', 'custom:foo')->firstOrFail();
        app(ProgressService::class)->complete($step);
        $this->assertSame(StepStatus::Completed, $step->refresh()->status);

        $this->service()->rename($first, 'Bar');

        $second = $this->service()->propose($learner, 'Foo', SkillIntent::Target, $goal);
        $this->assertInstanceOf(SkillProposal::class, $second);
        $this->assertNotSame($first->id, $second->id);

        $firstReq->refresh();
        $this->assertSame($first->id, $firstReq->skill_proposal_id);
        $this->assertSame('Bar', $firstReq->custom_skill_name);
        $this->assertSame('custom:foo', $firstReq->capability_key);

        $secondReq = GoalRequirement::query()->where('skill_proposal_id', $second->id)->firstOrFail();
        $this->assertNotSame($firstReq->id, $secondReq->id);
        $this->assertSame('Foo', $secondReq->custom_skill_name);
        $this->assertSame('custom:foo-2', $secondReq->capability_key);

        $step->refresh();
        $this->assertSame($firstReq->id, $step->goal_requirement_id);
        $this->assertSame('Bar', $step->skill_label);
        $this->assertSame('custom:foo', $step->outcome_key);
        $this->assertSame(StepStatus::Completed, $step->status);

        $recalculated = app(GapService::class)->recalculate($goal);
        $this->assertNotNull($recalculated->byKey('custom:foo'));
        $this->assertNotNull($recalculated->byKey('custom:foo-2'));
        $this->assertSame('Bar', $recalculated->byKey('custom:foo')?->skillLabel);
        $this->assertSame('Foo', $recalculated->byKey('custom:foo-2')?->skillLabel);
    }

    public function test_reproposing_declined_name_reopens_proposal_without_duplicates(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->create([
            'learner_id' => $learner->id,
            'raw_input' => 'Build interactive widgets with Foo',
            'agreed_outcome' => 'Build interactive widgets with Foo',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Draft,
        ]);

        $first = $this->service()->propose($learner, 'Foo', SkillIntent::Target, $goal);
        $this->assertInstanceOf(SkillProposal::class, $first);
        $this->service()->decline($first, 'Not ready yet');

        $reopened = $this->service()->propose($learner, 'Foo', SkillIntent::Target, $goal);
        $this->assertInstanceOf(SkillProposal::class, $reopened);
        $this->assertSame($first->id, $reopened->id);
        $this->assertSame(ProposalStatus::Pending, $reopened->status);
        $this->assertNull($reopened->reviewer_reason);

        $this->assertSame(1, SkillProposal::query()->where('learner_id', $learner->id)->count());
        $this->assertSame(1, GoalRequirement::query()->where('goal_id', $goal->id)->count());

        $gap = app(GapService::class)->recalculate($goal);
        $this->assertCount(1, $gap->items);
        $this->assertSame('custom:foo', $gap->items[0]->capabilityKey);

        $skill = $this->service()->approve($reopened);

        $targetSkills = LearnerSkill::query()
            ->where('learner_id', $learner->id)
            ->where('intent', SkillIntent::Target->value)
            ->get();
        $this->assertCount(1, $targetSkills);
        $this->assertSame($skill->id, $targetSkills->first()->skill_id);
        $this->assertNull($targetSkills->first()->custom_name);
        $this->assertSame(SkillLevel::Unknown, $targetSkills->first()->level);

        $requirements = GoalRequirement::query()->where('goal_id', $goal->id)->get();
        $this->assertCount(1, $requirements);
        $this->assertSame($skill->id, $requirements->first()->skill_id);
    }

    public function test_approve_with_shared_declined_proposal_keeps_declined_custom_skill(): void
    {
        $learner = Learner::factory()->create();

        $pending = $this->service()->propose($learner, 'Foo', SkillIntent::Target);
        $this->assertInstanceOf(SkillProposal::class, $pending);

        // Defensive check: if another declined proposal sharing the name already exists in DB,
        // approving the pending one leaves the custom row intact for the declined proposal.
        $declined = SkillProposal::factory()->create([
            'learner_id' => $learner->id,
            'proposed_name' => 'Foo',
            'intent' => SkillIntent::Target,
            'status' => ProposalStatus::Declined,
            'reviewer_reason' => 'Not ready yet',
        ]);

        $skill = $this->service()->approve($pending);

        $this->assertDatabaseHas('learner_skills', [
            'learner_id' => $learner->id,
            'skill_id' => $skill->id,
            'custom_name' => null,
            'intent' => SkillIntent::Target->value,
            'level' => SkillLevel::Unknown->value,
        ]);

        $this->assertDatabaseHas('learner_skills', [
            'learner_id' => $learner->id,
            'skill_id' => null,
            'custom_name' => 'Foo',
            'intent' => SkillIntent::Target->value,
        ]);

        $this->service()->rename($declined, 'FooPrivate');
        $this->assertDatabaseHas('learner_skills', [
            'learner_id' => $learner->id,
            'skill_id' => null,
            'custom_name' => 'FooPrivate',
            'intent' => SkillIntent::Target->value,
        ]);
    }

    public function test_rename_rejects_catalog_name_and_duplicate_open_proposal_name(): void
    {
        $learner = Learner::factory()->create();

        $first = $this->service()->propose($learner, 'OldTool', SkillIntent::Target);
        $second = $this->service()->propose($learner, 'OtherTool', SkillIntent::Target);
        $this->assertInstanceOf(SkillProposal::class, $first);
        $this->assertInstanceOf(SkillProposal::class, $second);
        $this->service()->decline($first, 'Too broad');

        try {
            $this->service()->rename($first, 'laravel');
            $this->fail('Expected DomainException when renaming to an existing catalog skill.');
        } catch (DomainException) {
            // expected
        }

        try {
            $this->service()->rename($first, 'othertool');
            $this->fail('Expected DomainException when renaming to another open proposal name.');
        } catch (DomainException) {
            // expected
        }

        $this->assertSame('OldTool', $first->refresh()->proposed_name);
    }

    public function test_known_approval_merges_level_and_evidence_across_duplicate_custom_rows(): void
    {
        $learner = Learner::factory()->create();
        $proposal = $this->service()->propose($learner, 'Zig', SkillIntent::Known);
        $this->assertInstanceOf(SkillProposal::class, $proposal);

        // Simulate a duplicate custom row with a higher level and evidence note (e.g. from CV import).
        LearnerSkill::query()->create([
            'learner_id' => $learner->id,
            'skill_id' => null,
            'custom_name' => 'Zig',
            'level' => SkillLevel::WorkIndependently,
            'intent' => SkillIntent::Known,
            'evidence_note' => 'Built a parser in Zig',
        ]);

        $skill = $this->service()->approve($proposal);

        $rows = LearnerSkill::query()
            ->where('learner_id', $learner->id)
            ->where('intent', SkillIntent::Known->value)
            ->get();

        $this->assertCount(1, $rows);
        $this->assertSame($skill->id, $rows->first()->skill_id);
        $this->assertNull($rows->first()->custom_name);
        $this->assertSame(SkillLevel::WorkIndependently, $rows->first()->level);
        $this->assertSame('Built a parser in Zig', $rows->first()->evidence_note);
    }

    public function test_match_into_excluded_target_requirement_restores_active_status(): void
    {
        $learner = Learner::factory()->create();
        $laravel = Skill::query()->findOrFail(4);
        $goal = Goal::factory()->create([
            'learner_id' => $learner->id,
            'raw_input' => 'Build a small dashboard with Laravel',
            'agreed_outcome' => 'Build a small dashboard with Laravel',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Draft,
        ]);

        $laravelCapability = app(CapabilityLibrary::class)->genericFor($laravel->name);
        $excludedReq = GoalRequirement::query()->create([
            'goal_id' => $goal->id,
            'skill_id' => $laravel->id,
            'skill_proposal_id' => null,
            'custom_skill_name' => null,
            'capability_key' => $laravelCapability->key,
            'source' => RequirementSource::Target,
            'required_level' => $laravelCapability->requiredLevel,
            'reason' => $laravelCapability->reason,
            'gap_status' => GapStatus::Excluded,
            'is_essential' => $laravelCapability->essential,
        ]);

        $proposal = $this->service()->propose($learner, 'Laravel framework', SkillIntent::Target, $goal);
        $this->assertInstanceOf(SkillProposal::class, $proposal);

        $this->service()->match($proposal, $laravel);

        $requirements = GoalRequirement::query()
            ->where('goal_id', $goal->id)
            ->where('skill_id', $laravel->id)
            ->get();

        $this->assertCount(1, $requirements);
        $this->assertSame($excludedReq->id, $requirements->first()->id);
        $this->assertSame(GapStatus::NeedsPractice, $requirements->first()->gap_status);
    }

    private function service(): ProposalService
    {
        return app(ProposalService::class);
    }
}
