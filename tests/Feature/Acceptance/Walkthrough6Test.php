<?php

declare(strict_types=1);

namespace Tests\Feature\Acceptance;

use App\Enums\GoalStatus;
use App\Enums\StepStatus;
use App\Models\Learner;
use App\Models\LearningStep;
use App\Support\CurrentLearner;
use Database\Seeders\LearnerSeeder;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Product walkthrough 6: complete the list endpoint step, return to the next
 * step, add authentication to the goal, preview the revision, apply it and
 * find the completed endpoint exercise alongside the new auth work.
 */
class Walkthrough6Test extends TestCase
{
    use RefreshDatabase;

    private const TASK_API = 'Build a Laravel API that lists tasks and accepts a new task.';

    private const AUTH_API = 'Build a Laravel API that lists tasks and accepts a new task with authentication.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
        $this->seed(LearnerSeeder::class);
    }

    public function test_progress_and_revision_keep_completed_credit(): void
    {
        $learner = Learner::query()->where('slug', 'django-api-builder')->firstOrFail();
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id]);

        $this->post(route('goals.store-description'), ['description' => self::TASK_API]);
        $goal = $learner->goals()->sole();
        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));
        $path = $goal->paths()->sole();

        // Complete the list endpoint step.
        $list = $path->steps()->where('outcome_key', 'laravel:list-endpoint')->sole();
        $this->get(route('path.show', $goal))->assertOk()->assertSee($list->title);
        $this->post(route('steps.complete', $list))->assertRedirect(route('path.show', $goal));
        $completedAt = $list->refresh()->completed_at?->toDateTimeString();
        $this->assertNotNull($completedAt);

        // Return and see the next step and the time left.
        $create = $path->steps()->where('outcome_key', 'laravel:create-endpoint')->sole();
        $this->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee('Next exercise')
            ->assertSee($create->exercise)
            ->assertSeeText('Time left: '.$create->estimated_minutes.' minutes');

        // Add authentication to the goal: the change is previewed first.
        $this->get(route('goals.edit', $goal))->assertOk()->assertSee(self::TASK_API);
        $this->put(route('goals.update', $goal), ['outcome' => self::AUTH_API])
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'goal']));

        $preview = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'goal']))
            ->assertOk()
            ->assertSee('class="diff-added', false)
            ->assertSee('class="diff-retained', false)
            ->assertSee($list->title)
            ->getContent();
        $this->assertStringContainsString('Restrict', $preview);
        $this->assertSame(0, $path->steps()->where('outcome_key', 'auth:restrict-access')->count());

        // Apply: the completed endpoint exercise sits alongside the new auth work.
        $this->assertSame(1, preg_match('/name="preview" value="([^"]+)"/', $preview, $shown), 'The preview has an apply form.');
        $this->post(route('revision.apply', $goal), ['preview' => $shown[1], 'source' => 'goal'])
            ->assertRedirect(route('path.show', $goal));

        $list->refresh();
        $this->assertSame(StepStatus::Completed, $list->status);
        $this->assertSame($completedAt, $list->completed_at?->toDateTimeString());
        $auth = $path->steps()->where('outcome_key', 'auth:restrict-access')->sole();
        $this->assertSame(StepStatus::Pending, $auth->status);
        $this->assertSame(1, $goal->paths()->count());
        $this->assertSame(GoalStatus::Active, $goal->refresh()->status);

        $keys = $path->steps()->get()->map(fn (LearningStep $s): string => $s->outcome_key)->all();
        $this->assertSame('laravel:list-endpoint', $keys[0], 'The completed endpoint exercise keeps its place first.');
        $this->assertContains('auth:restrict-access', $keys);

        $this->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee(self::AUTH_API)
            ->assertSee($list->title)
            ->assertSee($auth->title)
            ->assertSeeText('1 of 3 steps completed');
    }
}
