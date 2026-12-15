<?php

declare(strict_types=1);

namespace Tests\Feature\Goals;

use App\Data\GoalInterpretationResult;
use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Enums\GoalType;
use App\Enums\InterpretationMode;
use App\Enums\LlmFailureReason;
use App\Enums\RequirementSource;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\LearningPath;
use App\Models\Skill;
use App\Services\Capabilities\CapabilityLibrary;
use App\Services\Goals\GoalService;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class GoalServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_create_from_skills_records_known_and_target(): void
    {
        $learner = Learner::factory()->create();
        $laravel = Skill::query()->where('name', 'Laravel')->firstOrFail();
        $cpp = Skill::query()->where('name', 'C++')->firstOrFail();
        $python = Skill::query()->where('name', 'Python')->firstOrFail();
        $sql = Skill::query()->where('name', 'SQL')->firstOrFail();

        // Learner already has SQL as a Known skill with confirmed proficiency; it must stay untouched.
        LearnerSkill::factory()->create([
            'learner_id' => $learner->id,
            'skill_id' => $sql->id,
            'level' => SkillLevel::WorkIndependently,
            'intent' => SkillIntent::Known,
            'evidence_note' => 'Wrote SQL migrations in production',
        ]);

        $goal = $this->service()->createFromSkills(
            $learner,
            [$laravel->id, $cpp->id],
            [$python->id, $sql->id],
        );

        $this->assertSame(GoalStatus::Draft, $goal->status);
        $this->assertSame('Laravel, C++', $goal->raw_input);
        $this->assertSame('Build a Laravel API that lists tasks and accepts a new task.', $goal->agreed_outcome);
        $this->assertSame(GoalType::Stack, $goal->goal_type);
        $this->assertSame(InterpretationMode::Basic, $goal->interpretation_mode);
        $this->assertSame(LlmFailureReason::Disabled->value, $goal->fallback_reason);

        $knownPython = $learner->skills()->where('skill_id', $python->id)->first();
        $this->assertNotNull($knownPython);
        $this->assertSame(SkillIntent::Known, $knownPython->intent);
        $this->assertSame(SkillLevel::Unknown, $knownPython->level);

        $knownSqlRows = $learner->skills()->where('skill_id', $sql->id)->get();
        $this->assertCount(1, $knownSqlRows);
        $this->assertSame(SkillLevel::WorkIndependently, $knownSqlRows[0]->level);
        $this->assertSame('Wrote SQL migrations in production', $knownSqlRows[0]->evidence_note);

        $requirements = $goal->requirements()->orderBy('id')->get();
        $this->assertCount(2, $requirements);

        $library = app(CapabilityLibrary::class);

        $this->assertSame($laravel->id, $requirements[0]->skill_id);
        $this->assertSame(RequirementSource::Target, $requirements[0]->source);
        $this->assertSame($library->genericFor('Laravel')->key, $requirements[0]->capability_key);
        $this->assertSame(GapStatus::NeedsPractice, $requirements[0]->gap_status);

        $this->assertSame($cpp->id, $requirements[1]->skill_id);
        $this->assertSame(RequirementSource::Target, $requirements[1]->source);
        $this->assertSame($library->genericFor('C++')->key, $requirements[1]->capability_key);
        $this->assertSame(GapStatus::NeedsPractice, $requirements[1]->gap_status);
    }

    public function test_a_known_skill_can_also_be_a_target(): void
    {
        $learner = Learner::factory()->create();
        $php = Skill::query()->where('name', 'PHP')->firstOrFail();

        $goal = $this->service()->createFromSkills($learner, [$php->id], [$php->id]);

        $knownRows = $learner->skills()->where('skill_id', $php->id)->get();
        $this->assertCount(1, $knownRows);
        $this->assertSame(SkillIntent::Known, $knownRows[0]->intent);
        $this->assertSame(SkillLevel::Unknown, $knownRows[0]->level);

        $requirements = $goal->requirements()->get();
        $this->assertCount(1, $requirements);
        $this->assertSame($php->id, $requirements[0]->skill_id);
        $this->assertSame(RequirementSource::Target, $requirements[0]->source);
        $this->assertSame(app(CapabilityLibrary::class)->genericFor('PHP')->key, $requirements[0]->capability_key);
        $this->assertSame(GapStatus::NeedsPractice, $requirements[0]->gap_status);
    }

    public function test_create_from_description_saves_raw_input_and_mode(): void
    {
        $learner = Learner::factory()->create();

        // Concrete project goal with LLM disabled
        $concrete = $this->service()->createFromDescription($learner, 'Build a Laravel API that lists tasks');

        $this->assertSame(GoalStatus::Draft, $concrete->status);
        $this->assertSame('Build a Laravel API that lists tasks', $concrete->raw_input);
        $this->assertSame('Build a Laravel API that lists tasks', $concrete->agreed_outcome);
        $this->assertSame(GoalType::Project, $concrete->goal_type);
        $this->assertSame(InterpretationMode::Basic, $concrete->interpretation_mode);
        $this->assertSame(LlmFailureReason::Disabled->value, $concrete->fallback_reason);

        // Unrecognized role goal during forced outage -> manual draft with null agreed_outcome
        FakeLlmClient::bind()->failWith(LlmFailureReason::ForcedOutage);
        $manual = $this->service()->createFromDescription($learner, 'Become a backend developer');

        $this->assertSame(GoalStatus::Draft, $manual->status);
        $this->assertSame('Become a backend developer', $manual->raw_input);
        $this->assertNull($manual->agreed_outcome);
        $this->assertSame(GoalType::Role, $manual->goal_type);
        $this->assertSame(InterpretationMode::Manual, $manual->interpretation_mode);
        $this->assertSame(LlmFailureReason::ForcedOutage->value, $manual->fallback_reason);

        // Valid LLM response -> Llm mode with null fallback_reason
        FakeLlmClient::bind()->willInterpret(new GoalInterpretationResult(
            rawGoal: 'Grow as a backend engineer',
            suggestedOutcome: 'Build a Laravel API that lists tasks and accepts a new task.',
            goalType: GoalType::Role,
            targetSkillIds: [4],
            isConcrete: false,
            scopeNotes: 'Start with an in-memory store.',
            mode: InterpretationMode::Llm,
            fallbackReason: null,
        ));
        $fromLlm = $this->service()->createFromDescription($learner, 'Grow as a backend engineer');

        $this->assertSame('Grow as a backend engineer', $fromLlm->raw_input);
        $this->assertSame('Build a Laravel API that lists tasks and accepts a new task.', $fromLlm->agreed_outcome);
        $this->assertSame('Start with an in-memory store.', $fromLlm->scope_notes);
        $this->assertSame(GoalType::Role, $fromLlm->goal_type);
        $this->assertSame(InterpretationMode::Llm, $fromLlm->interpretation_mode);
        $this->assertNull($fromLlm->fallback_reason);
        $this->assertSame([4], $fromLlm->requirements()->pluck('skill_id')->all());
        $this->assertSame(0, $concrete->requirements()->count());
        $this->assertSame(0, $manual->requirements()->count());
    }

    public function test_update_outcome_saves_outcome_and_scope(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->service()->createFromDescription($learner, 'I want to learn Laravel');

        $updated = $this->service()->updateOutcome(
            $goal,
            'Build a Laravel API that lists tasks and filters by status.',
            'Keep storage in memory for the first milestone.',
        );

        $this->assertSame($goal->id, $updated->id);
        $this->assertSame('I want to learn Laravel', $updated->raw_input);
        $this->assertSame('Build a Laravel API that lists tasks and filters by status.', $updated->agreed_outcome);
        $this->assertSame('Keep storage in memory for the first milestone.', $updated->scope_notes);
        $this->assertSame(GoalStatus::Draft, $updated->status);

        $cleared = $this->service()->updateOutcome($updated, 'Build a Laravel API that lists tasks.', '   ');
        $this->assertNull($cleared->scope_notes);
    }

    public function test_context_returns_goal_context_and_maps_null_agreed_outcome(): void
    {
        $learner = Learner::factory()->create();
        $manual = $this->service()->createFromDescription($learner, 'Become a backend developer');
        $this->assertNull($manual->agreed_outcome);

        $manualContext = $this->service()->context($manual);
        $this->assertSame($manual->id, $manualContext->goalId);
        $this->assertSame('Become a backend developer', $manualContext->rawInput);
        $this->assertSame('Become a backend developer', $manualContext->agreedOutcome);
        $this->assertSame(GoalType::Role, $manualContext->goalType);
        $this->assertNull($manualContext->scopeNotes);

        $withOutcome = $this->service()->updateOutcome(
            $manual,
            'Build a Laravel API that lists tasks.',
            'No database yet.',
        );

        $context = $this->service()->context($withOutcome);
        $this->assertSame($withOutcome->id, $context->goalId);
        $this->assertSame('Become a backend developer', $context->rawInput);
        $this->assertSame('Build a Laravel API that lists tasks.', $context->agreedOutcome);
        $this->assertSame(GoalType::Role, $context->goalType);
        $this->assertSame('No database yet.', $context->scopeNotes);
    }

    public function test_sync_targets_adds_and_removes_only_target_rows_and_is_idempotent(): void
    {
        $goal = Goal::factory()->create();
        $php = Skill::query()->where('name', 'PHP')->firstOrFail();
        $sql = Skill::query()->where('name', 'SQL')->firstOrFail();
        $outcomeRow = GoalRequirement::factory()->create([
            'goal_id' => $goal->id,
            'skill_id' => $php->id,
            'capability_key' => 'laravel:list-endpoint',
            'source' => RequirementSource::Outcome,
        ]);
        $addedRow = GoalRequirement::factory()->create([
            'goal_id' => $goal->id,
            'skill_id' => $sql->id,
            'capability_key' => 'testing:feature-tests',
            'source' => RequirementSource::Added,
        ]);

        $this->service()->syncTargets($goal, [$sql->id, $php->id, $sql->id]);

        $targets = $goal->requirements()->where('source', RequirementSource::Target)->orderBy('id')->get();
        $this->assertSame([$sql->id, $php->id], $targets->pluck('skill_id')->all());
        $this->assertSame(
            [
                app(CapabilityLibrary::class)->genericFor('SQL')->key,
                app(CapabilityLibrary::class)->genericFor('PHP')->key,
            ],
            $targets->pluck('capability_key')->all(),
        );
        $this->assertSame(GapStatus::NeedsPractice, $targets[0]->gap_status);

        // A repeated sync keeps the same rows and what has been decided about them.
        $targets[0]->update(['gap_status' => GapStatus::Excluded]);
        $this->service()->syncTargets($goal, [$sql->id, $php->id]);

        $again = $goal->requirements()->where('source', RequirementSource::Target)->orderBy('id')->get();
        $this->assertSame($targets->pluck('id')->all(), $again->pluck('id')->all());
        $this->assertSame(GapStatus::Excluded, $again[0]->gap_status);

        $this->service()->syncTargets($goal, [$php->id]);
        $this->assertSame([$php->id], $goal->requirements()
            ->where('source', RequirementSource::Target)->pluck('skill_id')->all());

        $this->service()->syncTargets($goal, []);
        $this->assertSame(
            [$outcomeRow->id, $addedRow->id],
            $goal->requirements()->orderBy('id')->pluck('id')->all(),
        );
    }

    public function test_sync_targets_keeps_one_known_skill_and_one_target_requirement(): void
    {
        $learner = Learner::factory()->create();
        $php = Skill::query()->where('name', 'PHP')->firstOrFail();
        $goal = $this->service()->createFromSkills($learner, [$php->id], [$php->id]);

        $this->service()->syncTargets($goal, [$php->id]);

        $this->assertSame(1, $learner->skills()->where('skill_id', $php->id)->count());
        $this->assertSame(SkillIntent::Known, $learner->skills()->sole()->intent);
        $this->assertSame(1, $goal->requirements()->count());
    }

    public function test_describe_reports_the_interpretation_decision(): void
    {
        $learner = Learner::factory()->create();
        FakeLlmClient::bind()->willInterpret(new GoalInterpretationResult(
            rawGoal: 'Learn to build APIs',
            suggestedOutcome: 'Build one endpoint that returns two tasks.',
            goalType: GoalType::Stack,
            targetSkillIds: [],
            isConcrete: false,
            scopeNotes: null,
            mode: InterpretationMode::Llm,
            fallbackReason: null,
        ));

        $described = $this->service()->describe($learner, 'Learn to build APIs');

        $this->assertFalse($described['isConcrete']);
        $this->assertSame('Build one endpoint that returns two tasks.', $described['goal']->agreed_outcome);
    }

    public function test_save_draft_writes_drafts_without_a_path_only(): void
    {
        $sql = Skill::query()->where('name', 'SQL')->firstOrFail();
        $draft = Goal::factory()->create(['agreed_outcome' => 'Before']);
        $active = Goal::factory()->create(['agreed_outcome' => 'Before', 'status' => GoalStatus::Active]);
        $withPath = Goal::factory()->create(['agreed_outcome' => 'Before']);
        LearningPath::factory()->create(['goal_id' => $withPath->id]);

        $this->assertTrue($this->service()->saveDraft($draft, 'After', null, [$sql->id]));
        $this->assertSame('After', $draft->refresh()->agreed_outcome);
        $this->assertSame(1, $draft->requirements()->count());

        foreach ([$active, $withPath] as $established) {
            $this->assertFalse($this->service()->saveDraft($established, 'After', null, [$sql->id]));
            $this->assertSame('Before', $established->refresh()->agreed_outcome);
            $this->assertSame(0, $established->requirements()->count());
        }
    }

    public function test_describe_keeps_target_skills_for_concrete_non_curated_outcomes(): void
    {
        $learner = Learner::factory()->create();
        $docker = Skill::query()->where('name', 'Docker')->firstOrFail();
        $terraform = Skill::query()->where('name', 'Terraform')->firstOrFail();

        FakeLlmClient::bind()->willInterpret(new GoalInterpretationResult(
            rawGoal: 'Build a containerized platform with Terraform',
            suggestedOutcome: 'Build a containerized platform with Terraform.',
            goalType: GoalType::Project,
            targetSkillIds: [$docker->id, $terraform->id],
            isConcrete: true,
            scopeNotes: null,
            mode: InterpretationMode::Llm,
            fallbackReason: null,
        ));

        $result = $this->service()->describe($learner, 'Build a containerized platform with Terraform');

        $this->assertTrue($result['isConcrete']);
        $this->assertSame(
            [$docker->id, $terraform->id],
            $result['goal']->requirements()->orderBy('id')->pluck('skill_id')->all(),
        );
    }

    private function service(): GoalService
    {
        return app(GoalService::class);
    }
}
