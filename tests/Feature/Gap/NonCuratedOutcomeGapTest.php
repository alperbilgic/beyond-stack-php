<?php

declare(strict_types=1);

namespace Tests\Feature\Gap;

use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Enums\GoalType;
use App\Enums\RequirementSource;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\Skill;
use App\Services\Gap\GapService;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NonCuratedOutcomeGapTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_OUTCOME = 'Build and document a small platform that deploys a containerized application using infrastructure as code and a basic CI/CD pipeline. I want to be able to work as a Forward Deployed Engineer and a Platforms Engineer.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_non_curated_platform_outcome_derives_catalog_skill_requirements(): void
    {
        $learner = Learner::factory()->create();
        LearnerSkill::query()->create([
            'learner_id' => $learner->id,
            'skill_id' => Skill::query()->where('name', 'Docker')->firstOrFail()->id,
            'level' => SkillLevel::WorkIndependently,
            'intent' => SkillIntent::Known,
            'evidence_note' => 'Packaged production services with Dockerfiles.',
        ]);

        $goal = Goal::factory()->for($learner)->create([
            'raw_input' => 'I want to be a platforms engineer',
            'agreed_outcome' => self::PLATFORM_OUTCOME,
            'goal_type' => GoalType::Role,
            'status' => GoalStatus::Draft,
        ]);

        $service = app(GapService::class);
        $projected = $service->project($goal);

        $this->assertSame(
            ['skill:docker', 'skill:terraform', 'skill:github-actions', 'skill:devops'],
            array_map(static fn ($item): string => $item->capabilityKey, $projected->items),
        );
        $this->assertSame(GapStatus::CarriesOver, $projected->byKey('skill:docker')?->status);
        $this->assertSame(GapStatus::NeedsPractice, $projected->byKey('skill:terraform')?->status);
        $this->assertSame(0, $goal->requirements()->count(), 'project writes nothing.');

        $recalculated = $service->recalculate($goal);

        $this->assertSame(4, $goal->requirements()->count());
        $this->assertSame(
            ['skill:docker', 'skill:terraform', 'skill:github-actions', 'skill:devops'],
            array_map(static fn ($item): string => $item->capabilityKey, $recalculated->items),
        );
        $this->assertSame(
            RequirementSource::Outcome,
            $goal->requirements()->where('capability_key', 'skill:terraform')->sole()->source,
        );
    }

    public function test_non_curated_outcome_with_direct_catalog_skill_names_derives_them_in_order(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->for($learner)->create([
            'raw_input' => 'Build a CLI in Golang that exports metrics from Kubernetes',
            'agreed_outcome' => 'Build a CLI in Golang that exports metrics from Kubernetes.',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Draft,
        ]);

        $report = app(GapService::class)->recalculate($goal);

        $this->assertSame(
            ['skill:golang', 'skill:kubernetes'],
            array_map(static fn ($item): string => $item->capabilityKey, $report->items),
        );
    }

    public function test_unmatched_non_empty_outcome_without_targets_falls_back_to_deterministic_outcome_capability(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->for($learner)->create([
            'raw_input' => 'Build a WebAssembly audio synthesizer that plays a sine wave.',
            'agreed_outcome' => 'Build a WebAssembly audio synthesizer that plays a sine wave.',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Draft,
        ]);

        $service = app(GapService::class);
        $first = $service->recalculate($goal);

        $this->assertCount(1, $first->items);
        $this->assertStringStartsWith('outcome:', $first->items[0]->capabilityKey);
        $this->assertSame('Outcome milestone', $first->items[0]->skillLabel);
        $this->assertSame(GapStatus::NeedsPractice, $first->items[0]->status);

        $goal->update(['agreed_outcome' => 'Build a WebAssembly MIDI sequencer that exports WAV files.']);
        $second = $service->project($goal->refresh());

        $this->assertCount(1, $second->items);
        $this->assertNotSame($first->items[0]->capabilityKey, $second->items[0]->capabilityKey);
    }

    public function test_unmatched_outcome_with_existing_targets_does_not_add_synthetic_fallback(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->for($learner)->create([
            'raw_input' => 'Build a homepage that greets visitors.',
            'agreed_outcome' => 'Build a homepage that greets visitors.',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Draft,
        ]);

        GoalRequirement::query()->create([
            'goal_id' => $goal->id,
            'skill_id' => Skill::query()->where('name', 'Docker')->firstOrFail()->id,
            'capability_key' => 'skill:docker',
            'source' => RequirementSource::Target,
            'required_level' => SkillLevel::WorkIndependently,
            'reason' => 'The goal names Docker as a skill to learn.',
            'gap_status' => GapStatus::NeedsPractice,
            'is_essential' => false,
        ]);

        $report = app(GapService::class)->recalculate($goal);

        $this->assertSame(
            ['skill:docker'],
            array_map(static fn ($item): string => $item->capabilityKey, $report->items),
        );
    }

    public function test_relinked_target_keeps_its_stored_key_without_duplicating_derived_outcome_skill(): void
    {
        $learner = Learner::factory()->create();
        $goal = Goal::factory()->for($learner)->create([
            'raw_input' => 'Build a live search box with Htmx',
            'agreed_outcome' => 'Build a live search box with Htmx',
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Draft,
        ]);

        $htmx = Skill::query()->create([
            'name' => 'Htmx',
            'category' => 'frontend',
            'description' => 'HTML attributes for AJAX requests.',
        ]);

        GoalRequirement::query()->create([
            'goal_id' => $goal->id,
            'skill_id' => $htmx->id,
            'capability_key' => 'custom:htmx',
            'source' => RequirementSource::Target,
            'required_level' => SkillLevel::WorkIndependently,
            'reason' => 'The stated outcome needs Htmx.',
            'gap_status' => GapStatus::NeedsPractice,
            'is_essential' => true,
        ]);

        $report = app(GapService::class)->recalculate($goal);

        $this->assertSame(
            ['custom:htmx'],
            array_map(static fn ($item): string => $item->capabilityKey, $report->items),
        );
    }
}
