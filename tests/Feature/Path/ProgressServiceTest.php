<?php

declare(strict_types=1);

namespace Tests\Feature\Path;

use App\Enums\GoalStatus;
use App\Enums\PathStatus;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\LearningPath;
use App\Models\LearningStep;
use App\Services\Path\ProgressService;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        $summary = app(ProgressService::class)->summary(p: $path);

        $this->assertSame([$step1->id], $summary->completedStepIds);
        $this->assertSame($step2->id, $summary->nextStepId);
        $this->assertSame(70, $summary->remainingMinutes);
        $this->assertSame(90, $summary->totalMinutes);
        $this->assertFalse($summary->isComplete);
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
    }
}
