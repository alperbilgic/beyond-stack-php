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
use App\Services\Gap\GapService;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GapService::project reports what recalculate would store without writing,
 * so a revision preview can show a goal change before the learner applies it.
 */
class GapProjectionTest extends TestCase
{
    use RefreshDatabase;

    private const STORAGE_API = 'Build a Laravel API that lists tasks and stores tasks in a relational database.';

    private const AUTH_API = 'Build a Laravel API that lists tasks and accepts a new task with authentication.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_project_reports_what_recalculate_stores_without_writing(): void
    {
        $learner = Learner::factory()->create();
        $this->knows($learner, 'REST API', SkillLevel::Unknown);
        $goal = $this->goalFor($learner, self::STORAGE_API);
        $service = app(GapService::class);
        $service->recalculate($goal);

        // Learner edits that recalculate keeps.
        $goal->requirements()->where('capability_key', 'http:request-basics')->update(['clarification_answer' => 'no']);
        GoalRequirement::query()->create([
            'goal_id' => $goal->id,
            'skill_id' => Skill::query()->where('name', 'Docker')->firstOrFail()->id,
            'capability_key' => 'skill:docker',
            'source' => RequirementSource::Added,
            'required_level' => SkillLevel::WorkIndependently,
            'reason' => 'The goal names Docker as a skill to learn.',
            'gap_status' => GapStatus::NeedsPractice,
            'is_essential' => false,
        ]);

        // The outcome drops storage and adds authentication.
        $goal->update(['agreed_outcome' => self::AUTH_API]);
        $stored = GoalRequirement::query()->orderBy('id')->get()->toArray();

        $projected = $service->project($goal->refresh());

        $this->assertSame($stored, GoalRequirement::query()->orderBy('id')->get()->toArray(), 'project writes nothing.');
        $this->assertContains('sql:task-storage', array_column($stored, 'capability_key'));
        $this->assertNull($projected->byKey('sql:task-storage'));
        $this->assertNull($this->item($projected, 'auth:restrict-access')->requirementId, 'A requirement still to be added has no id.');
        $this->assertSame('no', $this->item($projected, 'http:request-basics')->clarificationAnswer);
        $this->assertSame('Docker', $this->item($projected, 'skill:docker')->skillLabel);

        $recalculated = $service->recalculate($goal);

        $this->assertSame($this->withoutNewIds($recalculated, $projected), $projected->toArray());
        foreach ($projected->items as $item) {
            if ($item->requirementId !== null) {
                $this->assertSame($item->requirementId, $this->item($recalculated, $item->capabilityKey)->requirementId);
            }
        }
    }

    public function test_project_of_a_recalculated_goal_equals_its_report(): void
    {
        $learner = Learner::factory()->create();
        $goal = $this->goalFor($learner, self::AUTH_API);
        $service = app(GapService::class);
        $service->recalculate($goal);

        $this->assertSame($service->report($goal)->toArray(), $service->project($goal)->toArray());
    }

    /**
     * The recalculated report with the ids the projection could not know yet
     * cleared.
     *
     * @return array<string, mixed>
     */
    private function withoutNewIds(GapReport $recalculated, GapReport $projected): array
    {
        $array = $recalculated->toArray();
        foreach ($array['items'] as $index => $item) {
            if ($projected->byKey($item['capabilityKey'])?->requirementId === null) {
                $array['items'][$index]['requirementId'] = null;
            }
        }

        return $array;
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

    private function knows(Learner $learner, string $skill, SkillLevel $level): LearnerSkill
    {
        return LearnerSkill::query()->create([
            'learner_id' => $learner->id,
            'skill_id' => Skill::query()->where('name', $skill)->firstOrFail()->id,
            'level' => $level,
            'intent' => SkillIntent::Known,
            'evidence_note' => null,
        ]);
    }

    private function item(GapReport $report, string $key): GapItem
    {
        $item = $report->byKey($key);
        $this->assertNotNull($item, "Gap item [{$key}] is missing.");

        return $item;
    }
}
