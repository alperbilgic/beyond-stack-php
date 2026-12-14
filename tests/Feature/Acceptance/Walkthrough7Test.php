<?php

declare(strict_types=1);

namespace Tests\Feature\Acceptance;

use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Enums\InterpretationMode;
use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;
use App\Enums\StepStatus;
use App\Models\Learner;
use App\Models\LearningPath;
use App\Models\Skill;
use App\Services\Llm\LlmOutageSwitch;
use App\Support\CurrentLearner;
use Database\Seeders\LearnerSeeder;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

/**
 * Product walkthrough 7: the LLM fails during goal interpretation (finish it
 * manually) and during path generation (a labeled basic path). A basic
 * exercise is completed, the LLM comes back, and Retry personalization keeps
 * the completed work.
 */
class Walkthrough7Test extends TestCase
{
    use RefreshDatabase;

    private const RAW_GOAL = 'I want to learn Laravel';

    private const OUTCOME = 'Build a Laravel API that lists tasks and accepts a new task.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
        $this->seed(LearnerSeeder::class);
        // The real client runs, so the simulated outage is what fails it.
        config(['llm.enabled' => true]);
        Http::preventStrayRequests();
    }

    public function test_llm_failure_and_retry_personalization_keep_completed_work(): void
    {
        $learner = Learner::query()->where('slug', 'api-consumer')->firstOrFail();
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id]);

        // Turn the outage on.
        $this->from(route('home'))->post(route('llm.outage'))->assertRedirect(route('home'));
        $this->assertTrue((bool) session(LlmOutageSwitch::SESSION_KEY));

        // Describe a goal: the text is kept, the outcome and skills are set by hand.
        $this->post(route('goals.store-description'), ['description' => self::RAW_GOAL]);
        $goal = $learner->goals()->sole();
        $this->assertSame(self::RAW_GOAL, $goal->raw_input);
        $this->assertSame(InterpretationMode::Basic, $goal->interpretation_mode);
        $this->assertSame(LlmFailureReason::ForcedOutage->value, $goal->fallback_reason);

        $laravel = Skill::query()->where('name', 'Laravel')->firstOrFail();
        $this->get(route('goals.outcome', $goal))->assertOk()->assertSee(self::RAW_GOAL)->assertSee('name="outcome"', false);
        $this->put(route('goals.outcome.update', $goal), [
            'outcome' => self::OUTCOME,
            'choose_skills' => '1',
            'target_skill_ids' => [$laravel->id],
        ])->assertRedirect(route('gap.show', $goal));
        $this->assertSame(self::OUTCOME, $goal->refresh()->agreed_outcome);
        $this->assertSame(self::RAW_GOAL, $goal->raw_input);

        // Build the path while the outage is on: a labeled basic path.
        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));
        $path = $goal->paths()->sole();
        $this->assertSame(PathGenerationMode::BasicFallback, $path->generation_mode);
        $this->assertSame(LlmFailureReason::ForcedOutage->value, $path->fallback_reason);
        $this->get(route('path.show', $goal))
            ->assertOk()
            ->assertSee('Basic path (LLM unavailable)')
            ->assertSee('Retry personalization');

        // Complete the first basic exercise.
        $first = $path->steps()->firstOrFail();
        $this->post(route('steps.complete', $first))->assertRedirect(route('path.show', $goal));
        $completedAt = $first->refresh()->completed_at?->toDateTimeString();
        $this->assertSame(StepStatus::Completed, $first->status);
        $firstInstructions = $first->instructionList();
        $this->assertGreaterThanOrEqual(3, count($firstInstructions), 'The basic step has guided instructions.');

        // The LLM is back.
        $this->from(route('path.show', $goal))->post(route('llm.outage'))->assertRedirect(route('path.show', $goal));
        $this->assertFalse((bool) session(LlmOutageSwitch::SESSION_KEY));
        $fake = FakeLlmClient::bind()->willPersonalize($this->personalized($path));

        // Retry personalization, preview, apply.
        $this->post(route('path.retry', $goal))
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'retry']));
        $preview = (string) $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))
            ->assertOk()
            ->assertSee('Personalized path')
            ->assertSee('class="diff-retained', false)
            ->assertSee($first->title)
            ->getContent();
        $this->assertSame(PathGenerationMode::BasicFallback, $path->refresh()->generation_mode);

        $this->assertSame(1, preg_match('/name="preview" value="([^"]+)"/', $preview, $shown), 'The preview has an apply form.');
        $this->post(route('revision.apply', $goal), ['preview' => $shown[1], 'source' => 'retry'])
            ->assertRedirect(route('path.show', $goal));
        $this->assertSame(1, $fake->calls('personalizePath'));

        $path->refresh();
        $this->assertSame(PathGenerationMode::Personalized, $path->generation_mode);
        $this->assertNull($path->fallback_reason);
        $first->refresh();
        $this->assertSame(StepStatus::Completed, $first->status);
        $this->assertSame($completedAt, $first->completed_at?->toDateTimeString());
        $this->assertSame($firstInstructions, $first->instructionList(), 'The completed step keeps its instructions.');
        foreach ($path->steps()->where('id', '!=', $first->id)->get() as $step) {
            $this->assertSame(self::personalizedInstructions($step->outcome_key), $step->instructionList());
        }
        $this->assertSame(1, $goal->paths()->count());

        $this->get(route('path.show', $goal))
            ->assertOk()
            ->assertDontSee('Basic path (LLM unavailable)')
            ->assertSee('Personalized path')
            ->assertSeeText('1 of '.$path->steps()->count());
        Http::assertNothingSent();
    }

    /**
     * The LLM's version of the stored steps: same outcomes, personalized text.
     */
    private function personalized(LearningPath $path): PersonalizedPathResult
    {
        $steps = [];
        foreach ($path->steps()->get() as $step) {
            $steps[] = new PlannedStep(
                $step->outcome_key,
                $step->skill_label,
                'Personalized: '.$step->title,
                'Personalized: '.$step->exercise,
                'You consumed REST APIs from React, so this builds on that.',
                $step->estimated_minutes,
                $step->completion_criterion,
                $step->goal_requirement_id,
                (bool) $step->is_optional,
                self::personalizedInstructions($step->outcome_key),
            );
        }

        return FakeLlmClient::steps(...$steps);
    }

    /**
     * @return list<string>
     */
    private static function personalizedInstructions(string $outcomeKey): array
    {
        return [
            "Open your project and find where {$outcomeKey} belongs.",
            'Write the smallest version that meets the completion criterion.',
            'Run it locally and compare the result with the completion criterion.',
        ];
    }
}
