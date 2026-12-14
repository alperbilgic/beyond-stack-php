<?php

declare(strict_types=1);

namespace Tests\Feature\Gap;

use App\Data\GapItem;
use App\Data\GapReport;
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
use App\Models\SkillProposal;
use App\Services\Gap\GapService;
use App\Services\Gap\LearnerEvidence;
use Database\Seeders\LearnerSeeder;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GapServiceTest extends TestCase
{
    use RefreshDatabase;

    private const TASK_API = 'Build a Laravel API that lists tasks and accepts a new task.';

    private const QUESTION = 'Have you implemented an endpoint yourself?';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
        $this->seed(LearnerSeeder::class);
    }

    public function test_builder_carries_over_http_basics_with_evidence(): void
    {
        $goal = $this->goalFor($this->seeded('django-api-builder'), self::TASK_API);

        $report = $this->service()->recalculate($goal);

        $basics = $this->item($report, 'http:request-basics');
        $this->assertSame(GapStatus::CarriesOver, $basics->status);
        $this->assertStringContainsString('Django', (string) $basics->skipReason);
        $this->assertSame('Your Django note says "Built REST endpoints with Django REST framework"', $basics->evidence);
        $this->assertNull($basics->clarificationQuestion);

        $this->assertSame(GapStatus::NeedsPractice, $this->item($report, 'laravel:list-endpoint')->status);
        $this->assertSame(GapStatus::NeedsPractice, $this->item($report, 'laravel:create-endpoint')->status);
        $this->assertNull($report->byKey('sql:task-storage'));
        $this->assertFalse($report->fullyCovered);

        $list = $this->item($report, 'laravel:list-endpoint');
        $this->assertSame('Laravel', $list->skillLabel);
        $this->assertSame($this->skillId('Laravel'), $list->skillId);
        $this->assertTrue($list->isEssential);
        $this->assertNotNull($list->requirementId);

        $this->assertSame(3, $goal->requirements()->count());
        $this->assertSame(
            ['http:request-basics', 'laravel:list-endpoint', 'laravel:create-endpoint'],
            $goal->requirements()->orderBy('id')->pluck('capability_key')->all(),
        );
        $this->assertSame(0, $goal->requirements()->where('source', '!=', RequirementSource::Outcome->value)->count());
    }

    public function test_consumer_needs_http_basics(): void
    {
        $consumer = $this->seeded('api-consumer');
        $goal = $this->goalFor($consumer, self::TASK_API);

        $report = $this->service()->recalculate($goal);

        $basics = $this->item($report, 'http:request-basics');
        $this->assertSame(GapStatus::NeedsPractice, $basics->status);
        $this->assertNull($basics->clarificationQuestion);
        $this->assertSame('Your REST API note says "Consumed REST APIs from the frontend"', $basics->evidence);
        $this->assertFalse(app(LearnerEvidence::class)->hasBuiltEndpoints($consumer));
        $this->assertTrue(app(LearnerEvidence::class)->hasBuiltEndpoints($this->seeded('django-api-builder')));
    }

    public function test_unclear_http_experience_asks_question(): void
    {
        $learner = Learner::factory()->create();
        $this->knows($learner, 'REST API', SkillLevel::Unknown);
        $goal = $this->goalFor($learner, self::TASK_API);

        $report = $this->service()->recalculate($goal);

        $basics = $this->item($report, 'http:request-basics');
        $this->assertSame(GapStatus::Uncertain, $basics->status);
        $this->assertSame(self::QUESTION, $basics->clarificationQuestion);
        $this->assertSame(
            self::QUESTION,
            GoalRequirement::query()->findOrFail($basics->requirementId)->clarification_question,
        );
    }

    public function test_no_api_skill_needs_http_basics(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner, self::TASK_API);

        $basics = $this->item($this->service()->recalculate($goal), 'http:request-basics');

        $this->assertSame(GapStatus::NeedsPractice, $basics->status);
        $this->assertNull($basics->clarificationQuestion);
    }

    public function test_unrelated_unknown_levels_get_no_question(): void
    {
        $learner = Learner::factory()->create();
        $this->knows($learner, 'Docker', SkillLevel::Unknown);
        $goal = $this->goalFor($learner, self::TASK_API);

        $report = $this->service()->recalculate($goal);

        $this->assertNull($report->byKey('skill:docker'));
        foreach ($report->items as $item) {
            $this->assertNotSame($this->skillId('Docker'), $item->skillId);
            $this->assertNull($item->clarificationQuestion);
        }
    }

    public function test_sql_requirement_reason_when_storing(): void
    {
        $learner = Learner::factory()->create();
        $this->knows($learner, 'SQL', SkillLevel::WorkIndependently, 'Wrote SQL queries and migrations');
        $goal = $this->goalFor($learner, 'Build a Laravel API that lists tasks and stores tasks in a relational database.');

        $sql = $this->item($this->service()->recalculate($goal), 'sql:task-storage');

        $this->assertSame('The outcome stores tasks in a relational database and queries them with SQL.', $sql->reason);
        $this->assertSame(GapStatus::CarriesOver, $sql->status);
        $this->assertSame('SQL', $sql->skillLabel);
        $this->assertSame('Your SQL note says "Wrote SQL queries and migrations"', $sql->evidence);
        $this->assertStringContainsString('SQL', (string) $sql->skipReason);
        $this->assertFalse($sql->isEssential);
    }

    public function test_recalculate_keeps_learner_edits(): void
    {
        $learner = Learner::factory()->create();
        $this->knows($learner, 'REST API', SkillLevel::Unknown);
        $goal = $this->goalFor($learner, 'Build a Laravel API that lists tasks and stores tasks in a relational database.');
        $service = $this->service();
        $service->recalculate($goal);

        $goal->requirements()->where('capability_key', 'sql:task-storage')->update(['gap_status' => GapStatus::Excluded->value]);
        $goal->requirements()->where('capability_key', 'http:request-basics')->update(['clarification_answer' => 'no']);
        GoalRequirement::query()->create([
            'goal_id' => $goal->id,
            'skill_id' => $this->skillId('Docker'),
            'capability_key' => 'skill:docker',
            'source' => RequirementSource::Added,
            'required_level' => SkillLevel::WorkIndependently,
            'reason' => 'The goal names Docker as a skill to learn.',
            'gap_status' => GapStatus::NeedsPractice,
            'is_essential' => false,
        ]);
        $count = $goal->requirements()->count();

        $report = $service->recalculate($goal);

        $this->assertSame($count, $goal->requirements()->count());
        $this->assertSame(GapStatus::Excluded, $this->item($report, 'sql:task-storage')->status);
        $this->assertNotContains('sql:task-storage', $report->keys());

        $basics = $this->item($report, 'http:request-basics');
        $this->assertSame('no', $basics->clarificationAnswer);
        $this->assertSame(GapStatus::NeedsPractice, $basics->status);

        $docker = $goal->requirements()->where('capability_key', 'skill:docker')->firstOrFail();
        $this->assertSame(RequirementSource::Added, $docker->source);
        $this->assertSame(GapStatus::NeedsPractice, $this->item($report, 'skill:docker')->status);

        $goal->requirements()->where('capability_key', 'http:request-basics')->update(['clarification_answer' => 'yes']);
        $this->assertSame(GapStatus::CarriesOver, $this->item($service->recalculate($goal), 'http:request-basics')->status);

        $goal->requirements()->where('capability_key', 'http:request-basics')->update(['clarification_answer' => 'skipped']);
        $skipped = $this->item($service->recalculate($goal), 'http:request-basics');
        $this->assertSame(GapStatus::Uncertain, $skipped->status);
        $this->assertSame('skipped', $skipped->clarificationAnswer);
    }

    public function test_target_requirements_from_goal_creation_are_kept(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner, self::TASK_API);
        foreach (['Docker', 'Laravel'] as $name) {
            GoalRequirement::query()->create([
                'goal_id' => $goal->id,
                'skill_id' => $this->skillId($name),
                'capability_key' => 'skill:'.strtolower($name),
                'source' => RequirementSource::Target,
                'required_level' => SkillLevel::WorkIndependently,
                'reason' => "The goal names {$name} as a skill to learn.",
                'gap_status' => GapStatus::NeedsPractice,
                'is_essential' => false,
            ]);
        }

        $report = $this->service()->recalculate($goal);

        $docker = $this->item($report, 'skill:docker');
        $this->assertSame($this->skillId('Docker'), $docker->skillId);
        $this->assertSame('Docker', $docker->skillLabel);
        $this->assertSame(GapStatus::NeedsPractice, $docker->status);
        $this->assertSame('The goal names Docker as a skill to learn.', $docker->reason);
        $this->assertFalse($docker->hasCatalogRelationships, 'Docker has no parent and no children in the catalog.');
        $this->assertTrue($this->item($report, 'laravel:list-endpoint')->hasCatalogRelationships);
        $this->assertSame(
            RequirementSource::Target,
            $goal->requirements()->where('capability_key', 'skill:docker')->firstOrFail()->source,
        );

        $this->assertNull($report->byKey('skill:laravel'), 'Laravel is covered by the outcome capabilities.');
        $this->assertNotNull($report->byKey('laravel:list-endpoint'));
        $this->assertTrue($goal->requirements()->where('capability_key', 'skill:laravel')->exists());

        $goal->update(['agreed_outcome' => 'Build a homepage that greets visitors.']);
        $edited = $this->service()->recalculate($goal);

        $laravel = $this->item($edited, 'skill:laravel');
        $this->assertSame($this->skillId('Laravel'), $laravel->skillId);
        $this->assertSame(GapStatus::NeedsPractice, $laravel->status);
        $this->assertSame(
            RequirementSource::Target,
            $goal->requirements()->where('capability_key', 'skill:laravel')->firstOrFail()->source,
        );
        $this->assertNull($edited->byKey('laravel:list-endpoint'));
        $this->assertNotNull($edited->byKey('skill:docker'));
    }

    public function test_custom_pending_target_has_no_relationships(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner, self::TASK_API);
        $proposal = SkillProposal::factory()->create(['learner_id' => $learner->id, 'proposed_name' => 'Htmx']);
        GoalRequirement::query()->create([
            'goal_id' => $goal->id,
            'skill_id' => null,
            'skill_proposal_id' => $proposal->id,
            'custom_skill_name' => 'Htmx',
            'capability_key' => 'custom:htmx',
            'source' => RequirementSource::Target,
            'required_level' => SkillLevel::WorkIndependently,
            'reason' => 'The stated outcome needs Htmx.',
            'gap_status' => GapStatus::NeedsPractice,
            'is_essential' => true,
        ]);

        $custom = $this->item($this->service()->recalculate($goal), 'custom:htmx');

        $this->assertFalse($custom->hasCatalogRelationships);
        $this->assertSame(GapStatus::NeedsPractice, $custom->status);
        $this->assertTrue($custom->isEssential);
        $this->assertNull($custom->skillId);
        $this->assertSame('Htmx', $custom->customSkillName);
        $this->assertSame('Htmx', $custom->skillLabel);
        $this->assertTrue($this->item($this->service()->report($goal), 'laravel:list-endpoint')->hasCatalogRelationships);
    }

    public function test_approved_proposal_target_keeps_its_key(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner, self::TASK_API);
        $proposal = SkillProposal::factory()->create(['learner_id' => $learner->id, 'proposed_name' => 'Htmx']);
        $requirement = GoalRequirement::query()->create([
            'goal_id' => $goal->id,
            'skill_id' => null,
            'skill_proposal_id' => $proposal->id,
            'custom_skill_name' => 'Htmx',
            'capability_key' => 'custom:htmx',
            'source' => RequirementSource::Target,
            'required_level' => SkillLevel::WorkIndependently,
            'reason' => 'The stated outcome needs Htmx.',
            'gap_status' => GapStatus::NeedsPractice,
            'is_essential' => true,
        ]);
        $this->service()->recalculate($goal);

        $approved = Skill::query()->create([
            'id' => (int) Skill::query()->max('id') + 1,
            'name' => 'Htmx',
            'parent_id' => null,
            'is_catalog' => true,
        ]);
        $requirement->refresh()->update(['skill_id' => $approved->id, 'custom_skill_name' => null]);

        $report = $this->service()->recalculate($goal);

        $htmx = $this->item($report, 'custom:htmx');
        $this->assertSame($approved->id, $htmx->skillId);
        $this->assertSame('Htmx', $htmx->skillLabel);
        $this->assertNull($report->byKey('skill:htmx'));
        $this->assertSame($requirement->id, $htmx->requirementId);
        $this->assertSame('custom:htmx', $requirement->refresh()->capability_key);
    }

    public function test_proposal_matched_to_a_covered_skill_stays_in_the_gap(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner, self::TASK_API);
        $proposal = SkillProposal::factory()->create(['learner_id' => $learner->id, 'proposed_name' => 'Laravel framework']);
        $requirement = GoalRequirement::query()->create([
            'goal_id' => $goal->id,
            'skill_id' => $this->skillId('Laravel'),
            'skill_proposal_id' => $proposal->id,
            'custom_skill_name' => null,
            'capability_key' => 'custom:laravel-framework',
            'source' => RequirementSource::Target,
            'required_level' => SkillLevel::WorkIndependently,
            'reason' => 'The stated outcome needs Laravel framework.',
            'gap_status' => GapStatus::NeedsPractice,
            'is_essential' => true,
        ]);

        $report = $this->service()->recalculate($goal);

        $matched = $this->item($report, 'custom:laravel-framework');
        $this->assertSame($requirement->id, $matched->requirementId);
        $this->assertSame($this->skillId('Laravel'), $matched->skillId);
        $this->assertContains('custom:laravel-framework', $report->keys());
        $this->assertNotNull($report->byKey('laravel:list-endpoint'));
        $this->assertSame('custom:laravel-framework', $requirement->refresh()->capability_key);
    }

    public function test_fully_covered_outcome(): void
    {
        $learner = Learner::factory()->create();
        $this->knows($learner, 'Laravel', SkillLevel::WorkIndependently, 'Built a task tracker API with Laravel');
        $this->knows($learner, 'PHP', SkillLevel::WorkIndependently);
        $this->knows($learner, 'REST API', SkillLevel::WorkIndependently, 'Implemented REST endpoints for a booking app');
        $goal = $this->goalFor($learner, self::TASK_API);

        $report = $this->service()->recalculate($goal);

        $this->assertTrue($report->fullyCovered);
        $this->assertSame([], $report->actionable());
        $evidence = implode("\n", $report->coverageEvidence);
        $this->assertStringContainsString('Laravel', $evidence);
        $this->assertStringContainsString('Built a task tracker API with Laravel', $evidence);
        $this->assertCount(count(array_unique($report->coverageEvidence)), $report->coverageEvidence);
    }

    public function test_report_follows_a_profile_correction_after_full_coverage(): void
    {
        $learner = Learner::factory()->create();
        $laravel = $this->knows($learner, 'Laravel', SkillLevel::WorkIndependently, 'Built a task tracker API with Laravel');
        $this->knows($learner, 'REST API', SkillLevel::WorkIndependently, 'Implemented REST endpoints for a booking app');
        $goal = $this->goalFor($learner, self::TASK_API);
        $this->assertTrue($this->service()->recalculate($goal)->fullyCovered);
        $stored = GoalRequirement::query()->orderBy('id')->get()->toArray();

        $laravel->update(['level' => SkillLevel::FollowExample]);
        $report = $this->service()->report($goal);

        $this->assertFalse($report->fullyCovered);
        $this->assertSame([], $report->coverageEvidence);
        $list = $this->item($report, 'laravel:list-endpoint');
        $this->assertSame(GapStatus::NeedsPractice, $list->status);
        $this->assertNull($list->skipReason);
        $this->assertSame($stored, GoalRequirement::query()->orderBy('id')->get()->toArray());
    }

    public function test_report_reads_without_writing(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner, self::TASK_API);
        $service = $this->service();

        $empty = $service->report($goal);
        $this->assertSame([], $empty->items);
        $this->assertFalse($empty->fullyCovered);
        $this->assertSame(0, GoalRequirement::query()->count());

        $calculated = $service->recalculate($goal);
        $before = GoalRequirement::query()->orderBy('id')->get()->toArray();
        $this->knows($learner, 'Laravel', SkillLevel::WorkIndependently, 'Built a task tracker API with Laravel');

        $read = $service->report($goal);

        $this->assertSame($before, GoalRequirement::query()->orderBy('id')->get()->toArray());
        $this->assertSame($calculated->keys(), $read->keys());
        $this->assertSame(GapStatus::NeedsPractice, $this->item($calculated, 'laravel:list-endpoint')->status);
        $this->assertSame(GapStatus::CarriesOver, $this->item($read, 'laravel:list-endpoint')->status);
        $this->assertSame($goal->id, $read->goalId);
    }

    private function service(): GapService
    {
        return app(GapService::class);
    }

    private function seeded(string $slug): Learner
    {
        return Learner::query()->where('slug', $slug)->firstOrFail();
    }

    private function goalFor(Learner $learner, string $outcome): Goal
    {
        return Goal::factory()->create([
            'learner_id' => $learner->id,
            'raw_input' => $outcome,
            'agreed_outcome' => $outcome,
            'goal_type' => GoalType::Project,
            'status' => GoalStatus::Draft,
        ]);
    }

    private function knows(Learner $learner, string $skill, SkillLevel $level, ?string $evidence = null): LearnerSkill
    {
        return LearnerSkill::query()->create([
            'learner_id' => $learner->id,
            'skill_id' => $this->skillId($skill),
            'level' => $level,
            'intent' => SkillIntent::Known,
            'evidence_note' => $evidence,
        ]);
    }

    private function skillId(string $name): int
    {
        return Skill::query()->where('name', $name)->firstOrFail()->id;
    }

    private function item(GapReport $report, string $key): GapItem
    {
        $item = $report->byKey($key);
        $this->assertNotNull($item, "Gap item [{$key}] is missing.");

        return $item;
    }
}
