<?php

declare(strict_types=1);

namespace Tests\Feature\Path;

use App\Data\GoalInterpretationResult;
use App\Enums\GoalStatus;
use App\Enums\GoalType;
use App\Enums\InterpretationMode;
use App\Enums\PathGenerationMode;
use App\Enums\PathStatus;
use App\Enums\RequirementSource;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Goal;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\LearningPath;
use App\Models\Skill;
use App\Support\CurrentLearner;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class NonCuratedRevisionFlowTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_OUTCOME = 'Build and document a small platform that deploys a containerized application using infrastructure as code and a basic CI/CD pipeline. I want to be able to work as a Forward Deployed Engineer and a Platforms Engineer.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_editing_a_zero_step_active_goal_to_platform_outcome_previews_added_steps_and_applies(): void
    {
        $learner = Learner::factory()->create();
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id]);

        LearnerSkill::query()->create([
            'learner_id' => $learner->id,
            'skill_id' => Skill::query()->where('name', 'AWS')->firstOrFail()->id,
            'level' => SkillLevel::WorkIndependently,
            'intent' => SkillIntent::Known,
            'evidence_note' => 'Operated AWS workloads.',
        ]);

        // Reproduce the exact legacy broken state: an active goal with a 0-step path and 0 requirements.
        $goal = Goal::factory()->for($learner)->create([
            'raw_input' => 'I want to be a platforms engineer',
            'agreed_outcome' => self::PLATFORM_OUTCOME,
            'goal_type' => GoalType::Role,
            'status' => GoalStatus::Active,
        ]);

        $path = LearningPath::query()->create([
            'goal_id' => $goal->id,
            'generation_mode' => PathGenerationMode::Personalized,
            'fallback_reason' => null,
            'total_estimated_minutes' => 0,
            'status' => PathStatus::Active,
        ]);

        $this->put(route('goals.update', $goal), ['outcome' => self::PLATFORM_OUTCOME])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'goal']));

        // Decision D6: previewing writes nothing to goal_requirements before apply.
        $this->assertSame(0, $goal->requirements()->count());

        $previewResponse = $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))
            ->assertOk()
            ->assertSee('Preview your goal change')
            ->assertDontSee('No changes: your path already matches this goal and skill gap.')
            ->assertSee('Docker')
            ->assertSee('Terraform')
            ->assertSee('GitHub Actions')
            ->assertSee('DevOps')
            ->assertSee('action="'.route('revision.apply', $goal).'"', false);

        $html = (string) $previewResponse->getContent();
        $this->assertSame(1, preg_match('/name="preview" value="([^"]+)"/', $html, $matches));

        $this->post(route('revision.apply', $goal), [
            'preview' => $matches[1],
            'source' => 'goal',
        ])->assertRedirect(route('path.show', $goal));

        $this->assertSame(4, $goal->requirements()->count());
        $this->assertSame(4, $path->steps()->count());
        $this->assertSame(
            ['skill:docker', 'skill:terraform', 'skill:github-actions', 'skill:devops'],
            $path->steps()->orderBy('sort_order')->pluck('outcome_key')->all(),
        );
    }

    public function test_editing_unmatched_abstract_outcome_twice_produces_a_real_revision_diff(): void
    {
        $learner = Learner::factory()->create();
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id]);

        $goal = Goal::factory()->for($learner)->create([
            'raw_input' => 'Build a WebAssembly audio synthesizer that plays a sine wave.',
            'agreed_outcome' => 'Build a WebAssembly audio synthesizer that plays a sine wave.',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Draft,
        ]);

        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));
        $path = $goal->paths()->sole();
        $this->assertSame(1, $path->steps()->count());

        $this->put(route('goals.update', $goal), [
            'outcome' => 'Build a WebAssembly MIDI sequencer that exports WAV files.',
        ])->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'goal']));

        $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))
            ->assertOk()
            ->assertDontSee('No changes: your path already matches this goal and skill gap.')
            ->assertSee('action="'.route('revision.apply', $goal).'"', false);
    }

    public function test_pathless_goal_edit_infers_llm_target_skills_when_deterministic_match_is_empty(): void
    {
        $learner = Learner::factory()->create();
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id]);

        $redis = Skill::query()->where('name', 'Redis')->firstOrFail();
        $typescript = Skill::query()->where('name', 'TypeScript')->firstOrFail();

        $goal = Goal::factory()->for($learner)->create([
            'raw_input' => 'Build a collaborative canvas',
            'agreed_outcome' => 'Build a collaborative canvas.',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Active,
        ]);

        $fake = FakeLlmClient::bind()->willInterpret(new GoalInterpretationResult(
            rawGoal: 'Build a real-time collaborative whiteboard with live cursors.',
            suggestedOutcome: 'Build a real-time collaborative whiteboard with live cursors.',
            goalType: GoalType::Project,
            targetSkillIds: [$typescript->id, $redis->id],
            isConcrete: true,
            scopeNotes: null,
            mode: InterpretationMode::Llm,
            fallbackReason: null,
        ));

        $this->put(route('goals.update', $goal), [
            'outcome' => 'Build a real-time collaborative whiteboard with live cursors.',
        ])->assertRedirect(route('gap.show', $goal));

        $this->assertSame(1, $fake->calls('interpretGoal'));
        $this->assertSame(
            [$typescript->id, $redis->id],
            $goal->requirements()
                ->where('source', RequirementSource::Target)
                ->orderBy('id')
                ->pluck('skill_id')
                ->all(),
        );
    }
}
