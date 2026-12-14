<?php

declare(strict_types=1);

namespace Tests\Feature\Models;

use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Enums\GoalType;
use App\Enums\InterpretationMode;
use App\Enums\PathGenerationMode;
use App\Enums\PathStatus;
use App\Enums\ProposalStatus;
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
use App\Models\SkillProposal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The catalog seeder does not exist before BASE Task 4, so these tests create
 * the skills they need.
 */
class SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_skill_keeps_explicit_id_and_parent(): void
    {
        Skill::create(['id' => 1, 'name' => 'PHP']);
        Skill::create(['id' => 4, 'name' => 'Laravel', 'parent_id' => 1]);

        $laravel = Skill::findOrFail(4);

        $this->assertSame('PHP', $laravel->parent?->name);
        $this->assertTrue($laravel->is_catalog);
        $this->assertSame([4], Skill::findOrFail(1)->children->modelKeys());
    }

    public function test_skill_without_id_takes_the_next_id_above_the_maximum(): void
    {
        Skill::create(['id' => 1336, 'name' => 'Highest']);

        $added = Skill::create(['name' => 'Htmx']);

        $this->assertSame(1337, $added->id);
    }

    public function test_enum_casts_round_trip(): void
    {
        $learnerSkill = LearnerSkill::factory()->create(['level' => SkillLevel::Unknown, 'intent' => SkillIntent::Target]);
        $requirement = GoalRequirement::factory()->create([
            'gap_status' => GapStatus::Excluded,
            'source' => RequirementSource::Added,
            'required_level' => SkillLevel::FollowExample,
        ]);
        $path = LearningPath::factory()->create([
            'generation_mode' => PathGenerationMode::BasicFallback,
            'fallback_reason' => 'transport',
            'status' => PathStatus::Completed,
        ]);
        $goal = Goal::factory()->create([
            'goal_type' => GoalType::Role,
            'status' => GoalStatus::Active,
            'interpretation_mode' => InterpretationMode::Manual,
        ]);
        $proposal = SkillProposal::factory()->create(['intent' => SkillIntent::Known, 'status' => ProposalStatus::Declined]);
        $step = LearningStep::factory()->create(['status' => StepStatus::Completed, 'completed_at' => now()]);

        $this->assertSame(SkillLevel::Unknown, $learnerSkill->fresh()?->level);
        $this->assertSame(SkillIntent::Target, $learnerSkill->fresh()->intent);
        $this->assertSame(GapStatus::Excluded, $requirement->fresh()?->gap_status);
        $this->assertSame(RequirementSource::Added, $requirement->fresh()->source);
        $this->assertSame(SkillLevel::FollowExample, $requirement->fresh()->required_level);
        $this->assertSame(PathGenerationMode::BasicFallback, $path->fresh()?->generation_mode);
        $this->assertSame(PathStatus::Completed, $path->fresh()->status);
        $this->assertSame('transport', $path->fresh()->fallback_reason);
        $this->assertSame(GoalType::Role, $goal->fresh()?->goal_type);
        $this->assertSame(GoalStatus::Active, $goal->fresh()->status);
        $this->assertSame(InterpretationMode::Manual, $goal->fresh()->interpretation_mode);
        $this->assertSame(SkillIntent::Known, $proposal->fresh()?->intent);
        $this->assertSame(ProposalStatus::Declined, $proposal->fresh()->status);
        $this->assertSame(StepStatus::Completed, $step->fresh()?->status);
        $this->assertNotNull($step->fresh()->completed_at?->toDateTimeString());
    }

    public function test_columns_have_their_defaults(): void
    {
        $step = LearningStep::factory()->create();
        $goal = Goal::factory()->create();

        $this->assertFalse($step->fresh()?->is_optional);
        $this->assertNull($goal->fresh()?->interpretation_mode);
        $this->assertNull($goal->fresh()->fallback_reason);
    }

    public function test_learner_current_goal_prefers_latest_open_goal(): void
    {
        $learner = Learner::factory()->create();
        $draft = Goal::factory()->for($learner)->create(['status' => GoalStatus::Draft, 'created_at' => now()->subDay()]);
        Goal::factory()->for($learner)->create(['status' => GoalStatus::Completed, 'created_at' => now()]);

        $this->assertTrue($draft->is($learner->currentGoal()));
    }

    public function test_learner_current_goal_falls_back_to_latest_completed_goal(): void
    {
        $learner = Learner::factory()->create();
        $this->assertNull($learner->currentGoal());

        Goal::factory()->for($learner)->create(['status' => GoalStatus::Completed, 'created_at' => now()->subDay()]);
        $latest = Goal::factory()->for($learner)->create(['status' => GoalStatus::Completed, 'created_at' => now()]);

        $this->assertTrue($latest->is($learner->currentGoal()));
    }

    public function test_goal_active_path_and_ordered_steps(): void
    {
        $goal = Goal::factory()->create();
        $this->assertNull($goal->activePath());

        $active = LearningPath::factory()->for($goal)->create(['status' => PathStatus::Active]);
        LearningPath::factory()->for($goal)->create(['status' => PathStatus::Completed]);
        LearningStep::factory()->for($active, 'path')->create(['sort_order' => 2]);
        LearningStep::factory()->for($active, 'path')->create(['sort_order' => 1]);

        $this->assertTrue($active->is($goal->activePath()));
        $this->assertSame([1, 2], $active->steps->pluck('sort_order')->all());
    }

    public function test_learner_skill_label_uses_custom_name_without_skill(): void
    {
        $custom = LearnerSkill::factory()->create(['skill_id' => null, 'custom_name' => 'Htmx']);
        $listed = LearnerSkill::factory()->for(Skill::factory()->state(['name' => 'Laravel']))->create();

        $this->assertSame('Htmx', $custom->label());
        $this->assertSame('Laravel', $listed->label());
    }

    public function test_relations_resolve_both_ways(): void
    {
        $learner = Learner::factory()->create();
        $skill = Skill::factory()->create();
        $learnerSkill = LearnerSkill::factory()->for($learner)->for($skill)->create();
        $proposal = SkillProposal::factory()->for($learner)->create(['resolved_skill_id' => $skill->id]);
        $goal = Goal::factory()->for($learner)->create();
        $requirement = GoalRequirement::factory()->for($goal)->for($skill)->create(['skill_proposal_id' => $proposal->id]);
        $path = LearningPath::factory()->for($goal)->create();
        $step = LearningStep::factory()->for($path, 'path')->create(['goal_requirement_id' => $requirement->id]);

        $this->assertTrue($learner->skills->contains($learnerSkill));
        $this->assertTrue($learner->proposals->contains($proposal));
        $this->assertTrue($learner->goals->contains($goal));
        $this->assertTrue($skill->learnerSkills->contains($learnerSkill));
        $this->assertTrue($learner->is($learnerSkill->learner));
        $this->assertTrue($skill->is($learnerSkill->skill));
        $this->assertTrue($learner->is($proposal->learner));
        $this->assertTrue($skill->is($proposal->resolvedSkill));
        $this->assertTrue($learner->is($goal->learner));
        $this->assertTrue($goal->requirements->contains($requirement));
        $this->assertTrue($goal->paths->contains($path));
        $this->assertTrue($goal->is($requirement->goal));
        $this->assertTrue($skill->is($requirement->skill));
        $this->assertTrue($proposal->is($requirement->proposal));
        $this->assertTrue($goal->is($path->goal));
        $this->assertTrue($path->is($step->path));
        $this->assertTrue($requirement->is($step->requirement));
    }

    public function test_deleting_learner_cascades_to_owned_rows(): void
    {
        $learner = Learner::factory()->create();
        LearnerSkill::factory()->for($learner)->create();
        SkillProposal::factory()->for($learner)->create();
        $goal = Goal::factory()->for($learner)->create();
        $requirement = GoalRequirement::factory()->for($goal)->create();
        $path = LearningPath::factory()->for($goal)->create();
        LearningStep::factory()->for($path, 'path')->create(['goal_requirement_id' => $requirement->id]);

        $learner->delete();

        foreach (['learner_skills', 'skill_proposals', 'goals', 'goal_requirements', 'learning_paths', 'learning_steps'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseCount('skills', 2);
    }

    public function test_deleting_a_referenced_row_keeps_the_rows_pointing_at_it(): void
    {
        $skill = Skill::factory()->create();
        $child = Skill::factory()->create(['parent_id' => $skill->id]);
        $learnerSkill = LearnerSkill::factory()->for($skill)->create();
        $proposal = SkillProposal::factory()->create(['resolved_skill_id' => $skill->id]);
        $requirement = GoalRequirement::factory()->for($skill)->create(['skill_proposal_id' => $proposal->id]);
        $step = LearningStep::factory()->create(['goal_requirement_id' => $requirement->id]);

        $skill->delete();

        $this->assertNull($child->fresh()?->parent_id);
        $this->assertNull($learnerSkill->fresh()?->skill_id);
        $this->assertNull($proposal->fresh()?->resolved_skill_id);
        $this->assertNull($requirement->fresh()?->skill_id);

        $proposal->delete();
        $this->assertNull($requirement->fresh()->skill_proposal_id);

        $requirement->delete();
        $this->assertNotNull($step->fresh());
        $this->assertNull($step->fresh()->goal_requirement_id);
    }
}
