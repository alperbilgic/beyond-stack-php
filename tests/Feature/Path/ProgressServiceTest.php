<?php

declare(strict_types=1);

namespace Tests\Feature\Path;

use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Enums\PathStatus;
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
use App\Services\Path\ProgressService;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PDO;
use Tests\TestCase;

class ProgressServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_summary_counts_next_and_remaining(): void
    {
        $goal = Goal::factory()->create(['status' => GoalStatus::Active]);
        $path = LearningPath::factory()->for($goal)->create([
            'status' => PathStatus::Active,
            'total_estimated_minutes' => 90,
        ]);

        $step1 = LearningStep::factory()->for($path, 'path')->create([
            'estimated_minutes' => 20,
            'status' => StepStatus::Completed,
            'completed_at' => now()->subHour(),
            'sort_order' => 1,
            'is_optional' => false,
        ]);
        $step2 = LearningStep::factory()->for($path, 'path')->create([
            'estimated_minutes' => 30,
            'status' => StepStatus::Pending,
            'sort_order' => 2,
            'is_optional' => false,
        ]);
        LearningStep::factory()->for($path, 'path')->create([
            'estimated_minutes' => 40,
            'status' => StepStatus::Pending,
            'sort_order' => 3,
            'is_optional' => false,
        ]);

        $service = app(ProgressService::class);
        $summary = $service->summary(p: $path);

        $this->assertSame([$step1->id], $summary->completedStepIds);
        $this->assertSame($step2->id, $summary->nextStepId);
        $this->assertSame(70, $summary->remainingMinutes);
        $this->assertSame(90, $summary->totalMinutes);
        $this->assertFalse($summary->isComplete);
        $this->assertSame(33, $service->progressPercent($path));
    }

    public function test_completing_last_step_closes_path_and_goal(): void
    {
        $goal = Goal::factory()->create(['status' => GoalStatus::Active]);
        $path = LearningPath::factory()->for($goal)->create([
            'status' => PathStatus::Active,
            'total_estimated_minutes' => 50,
        ]);

        $step1 = LearningStep::factory()->for($path, 'path')->create([
            'estimated_minutes' => 20,
            'status' => StepStatus::Completed,
            'completed_at' => now()->subMinutes(30),
            'sort_order' => 1,
            'is_optional' => false,
        ]);
        $step2 = LearningStep::factory()->for($path, 'path')->create([
            'estimated_minutes' => 30,
            'status' => StepStatus::Pending,
            'sort_order' => 2,
            'is_optional' => false,
        ]);

        $service = app(ProgressService::class);
        $service->complete(s: $step2);

        $step2->refresh();
        $path->refresh();
        $goal->refresh();

        $this->assertSame(StepStatus::Completed, $step2->status);
        $this->assertNotNull($step2->completed_at);
        $this->assertSame(PathStatus::Completed, $path->status);
        $this->assertSame(GoalStatus::Completed, $goal->status);

        $summary = $service->summary($path);
        $this->assertSame([$step1->id, $step2->id], $summary->completedStepIds);
        $this->assertNull($summary->nextStepId);
        $this->assertSame(0, $summary->remainingMinutes);
        $this->assertSame(50, $summary->totalMinutes);
        $this->assertTrue($summary->isComplete);
        $this->assertSame(100, $service->progressPercent($path));
    }

    public function test_complete_is_idempotent(): void
    {
        $goal = Goal::factory()->create(['status' => GoalStatus::Active]);
        $path = LearningPath::factory()->for($goal)->create([
            'status' => PathStatus::Active,
            'total_estimated_minutes' => 40,
        ]);

        $step1 = LearningStep::factory()->for($path, 'path')->create([
            'estimated_minutes' => 20,
            'status' => StepStatus::Pending,
            'sort_order' => 1,
            'is_optional' => false,
        ]);
        LearningStep::factory()->for($path, 'path')->create([
            'estimated_minutes' => 20,
            'status' => StepStatus::Pending,
            'sort_order' => 2,
            'is_optional' => false,
        ]);

        $staleCopy = LearningStep::query()->findOrFail($step1->id);

        $service = app(ProgressService::class);
        $service->complete($step1);

        $firstCompletedAt = $step1->fresh()->completed_at;
        $this->assertNotNull($firstCompletedAt);

        $this->travel(10)->minutes();

        $service->complete($step1);
        $service->complete($staleCopy);

        $secondCompletedAt = $step1->fresh()->completed_at;
        $this->assertNotNull($secondCompletedAt);
        $this->assertTrue($firstCompletedAt->equalTo($secondCompletedAt));
        $this->assertSame(PathStatus::Active, $path->fresh()->status);
    }

    public function test_optional_steps_do_not_block_completion(): void
    {
        $goal = Goal::factory()->create(['status' => GoalStatus::Active]);
        $path = LearningPath::factory()->for($goal)->create([
            'status' => PathStatus::Active,
            'total_estimated_minutes' => 35,
        ]);

        $optional = LearningStep::factory()->for($path, 'path')->create([
            'title' => 'Optional: Call a sample endpoint',
            'estimated_minutes' => 15,
            'status' => StepStatus::Pending,
            'sort_order' => 1,
            'is_optional' => true,
        ]);
        $required = LearningStep::factory()->for($path, 'path')->create([
            'title' => 'Create GET /tasks in Laravel',
            'estimated_minutes' => 20,
            'status' => StepStatus::Pending,
            'sort_order' => 2,
            'is_optional' => false,
        ]);

        $service = app(ProgressService::class);

        $before = $service->summary($path);
        $this->assertSame([], $before->completedStepIds);
        $this->assertSame($optional->id, $before->nextStepId);
        $this->assertSame(20, $before->remainingMinutes);
        $this->assertSame(35, $before->totalMinutes);
        $this->assertFalse($before->isComplete);
        $this->assertSame(0, $service->progressPercent($path));

        $service->complete($required);

        $path->refresh();
        $goal->refresh();

        $this->assertSame(PathStatus::Completed, $path->status);
        $this->assertSame(GoalStatus::Completed, $goal->status);

        $after = $service->summary($path);
        $this->assertSame([$required->id], $after->completedStepIds);
        $this->assertNull($after->nextStepId);
        $this->assertSame(0, $after->remainingMinutes);
        $this->assertSame(35, $after->totalMinutes);
        $this->assertTrue($after->isComplete);
        $this->assertSame(100, $service->progressPercent($path));
    }

    public function test_carried_evidence_uses_known_notes_only_and_neutral_fallback(): void
    {
        $learner = Learner::factory()->create();
        $restApi = Skill::query()->where('name', 'REST API')->firstOrFail();
        $sql = Skill::query()->where('name', 'SQL')->firstOrFail();
        $php = Skill::query()->where('name', 'PHP')->firstOrFail();

        // Target note must NOT be used as prior experience.
        LearnerSkill::factory()->for($learner)->create([
            'skill_id' => $sql->id,
            'intent' => SkillIntent::Target,
            'level' => SkillLevel::Unknown,
            'evidence_note' => 'Target note that should never appear as prior experience',
        ]);
        LearnerSkill::factory()->for($learner)->create([
            'skill_id' => $php->id,
            'intent' => SkillIntent::Known,
            'level' => SkillLevel::WorkIndependently,
            'evidence_note' => 'Maintained PHP services for two years.',
        ]);
        LearnerSkill::factory()->for($learner)->create([
            'skill_id' => null,
            'custom_name' => 'Htmx',
            'intent' => SkillIntent::Known,
            'level' => SkillLevel::WorkIndependently,
            'evidence_note' => 'Built interactive partial pages with Htmx.',
        ]);

        $goal = Goal::factory()->for($learner)->create(['status' => GoalStatus::Active]);

        GoalRequirement::factory()->for($goal)->create([
            'skill_id' => $restApi->id,
            'capability_key' => 'http:request-basics',
            'source' => RequirementSource::Outcome,
            'gap_status' => GapStatus::CarriesOver,
            'reason' => 'Outcome requirement reason for REST API',
            'skip_reason' => 'Carried over from Django API work.',
        ]);
        GoalRequirement::factory()->for($goal)->create([
            'skill_id' => $sql->id,
            'capability_key' => 'sql:task-storage',
            'source' => RequirementSource::Outcome,
            'gap_status' => GapStatus::CarriesOver,
            'reason' => 'The outcome stores tasks in a relational database and queries them with SQL.',
            'skip_reason' => null,
        ]);
        GoalRequirement::factory()->for($goal)->create([
            'skill_id' => $php->id,
            'capability_key' => 'skill:php',
            'source' => RequirementSource::Outcome,
            'gap_status' => GapStatus::CarriesOver,
            'reason' => 'Outcome requirement reason for PHP',
            'skip_reason' => null,
        ]);
        GoalRequirement::factory()->for($goal)->create([
            'skill_id' => null,
            'custom_skill_name' => 'htmx',
            'capability_key' => 'custom:htmx',
            'source' => RequirementSource::Target,
            'gap_status' => GapStatus::CarriesOver,
            'reason' => 'Outcome requirement reason for Htmx',
            'skip_reason' => null,
        ]);

        $carried = app(ProgressService::class)->carriedEvidence($goal, $learner);

        $this->assertSame([
            ['label' => 'REST API', 'evidence' => 'Carried over from Django API work.'],
            ['label' => 'SQL', 'evidence' => 'Covered by your existing skill profile.'],
            ['label' => 'PHP', 'evidence' => 'Maintained PHP services for two years.'],
            ['label' => 'htmx', 'evidence' => 'Built interactive partial pages with Htmx.'],
        ], $carried);
    }

    public function test_complete_retries_when_sqlite_is_briefly_locked(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'progress-lock-');
        $this->assertIsString($path);

        $previousDefault = Config::get('database.default');
        $connection = 'progress_lock_sqlite';
        Config::set("database.connections.{$connection}", [
            'driver' => 'sqlite',
            'database' => $path,
            'prefix' => '',
            'foreign_key_constraints' => true,
            'busy_timeout' => 50,
        ]);
        Config::set('database.default', $connection);

        try {
            $this->artisan('migrate', ['--database' => $connection])->assertSuccessful();

            $learner = Learner::factory()->create();
            $goal = Goal::factory()->for($learner)->create(['status' => GoalStatus::Active]);
            $learningPath = LearningPath::factory()->for($goal)->create([
                'status' => PathStatus::Active,
                'total_estimated_minutes' => 20,
            ]);
            $step = LearningStep::factory()->for($learningPath, 'path')->create([
                'estimated_minutes' => 20,
                'status' => StepStatus::Pending,
                'sort_order' => 1,
                'is_optional' => false,
            ]);

            $other = new PDO("sqlite:{$path}");
            $other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $other->exec('BEGIN IMMEDIATE TRANSACTION');

            $released = false;
            Sleep::fake();
            Sleep::whenFakingSleep(function () use ($other, &$released): void {
                if (! $released) {
                    $released = true;
                    $other->exec('ROLLBACK');
                }
            });

            app(ProgressService::class)->complete($step);

            $this->assertTrue($released, 'Expected complete() to back off and retry after lock contention.');
            $this->assertSame(StepStatus::Completed, $step->fresh()->status);
            $this->assertSame(PathStatus::Completed, $learningPath->fresh()->status);
            $this->assertSame(GoalStatus::Completed, $goal->fresh()->status);
            $this->assertFalse(DB::connection($connection)->getPdo()->inTransaction());
        } finally {
            Sleep::fake(false);
            DB::purge($connection);
            Config::set('database.default', $previousDefault);
            @unlink($path);
        }
    }
}
