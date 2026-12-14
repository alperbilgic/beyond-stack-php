<?php

declare(strict_types=1);

namespace Tests\Feature\Acceptance;

use App\Models\Goal;
use App\Models\Learner;
use App\Models\Skill;
use Database\Seeders\LearnerSeeder;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Product walkthrough 2: a catalog target with an edited outcome, and a
 * concrete project goal that goes straight to the gap preview. Both are
 * saved and reopen in a fresh session.
 */
class Walkthrough2Test extends TestCase
{
    use RefreshDatabase;

    private const SUGGESTION = 'Build a Laravel API that lists tasks and accepts a new task.';

    private const EDITED_OUTCOME = 'Build a Laravel API that lists my books and accepts a new book.';

    private const SCOPE_NOTES = 'No frontend, JSON only.';

    private const CONCRETE_GOAL = 'Build a Laravel API that lists tasks';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
        $this->seed(LearnerSeeder::class);
    }

    public function test_catalog_target_and_concrete_goal_are_saved_and_reopen(): void
    {
        $learner = Learner::query()->where('slug', 'api-consumer')->firstOrFail();
        $this->post(route('learners.switch', $learner))->assertRedirect(route('home'));
        $laravel = Skill::query()->where('name', 'Laravel')->firstOrFail();

        // Select Laravel from the catalog and edit the proposed outcome.
        $this->post(route('goals.store-skills'), ['target_skill_ids' => [$laravel->id]]);
        $catalogGoal = $learner->goals()->sole();
        $this->get(route('goals.outcome', $catalogGoal))
            ->assertOk()
            ->assertSee('>'.self::SUGGESTION.'</textarea>', false);

        $this->put(route('goals.outcome.update', $catalogGoal), [
            'outcome' => self::EDITED_OUTCOME,
            'scope_notes' => self::SCOPE_NOTES,
        ])->assertRedirect(route('gap.show', $catalogGoal));

        $this->assertOutcomeAboveGap($this->get(route('gap.show', $catalogGoal)), self::EDITED_OUTCOME);

        // Separately, a concrete project goal lands directly on the gap preview.
        $response = $this->post(route('goals.store-description'), ['description' => self::CONCRETE_GOAL]);
        /** @var Goal $concreteGoal */
        $concreteGoal = $learner->goals()->latest('id')->firstOrFail();
        $response->assertRedirect(route('gap.show', $concreteGoal));
        $this->assertSame(self::CONCRETE_GOAL, $concreteGoal->agreed_outcome);

        $this->assertOutcomeAboveGap($this->get(route('gap.show', $concreteGoal)), self::CONCRETE_GOAL);

        // A fresh session: switch back to the learner and reopen everything.
        $this->flushSession();
        $this->get(route('gap.show', $catalogGoal))->assertRedirect(route('learners.index'));
        $this->post(route('learners.switch', $learner))->assertRedirect(route('home'));

        $this->get(route('profile.show'))
            ->assertOk()
            ->assertSee('API Consumer')
            ->assertSee('React.js')
            ->assertSee('Consumed REST APIs from the frontend');

        $this->get(route('goals.outcome', $catalogGoal))
            ->assertOk()
            ->assertSee('Laravel')
            ->assertSee('>'.self::EDITED_OUTCOME.'</textarea>', false)
            ->assertSee(self::SCOPE_NOTES);

        $this->assertOutcomeAboveGap($this->get(route('gap.show', $catalogGoal)), self::EDITED_OUTCOME)
            ->assertSee(self::SCOPE_NOTES);

        $this->get(route('goals.outcome', $concreteGoal))
            ->assertOk()
            ->assertSee(self::CONCRETE_GOAL);
        $this->assertOutcomeAboveGap($this->get(route('gap.show', $concreteGoal)), self::CONCRETE_GOAL);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return TestResponse<Response>
     */
    private function assertOutcomeAboveGap(TestResponse $response, string $outcome): TestResponse
    {
        $response->assertOk();
        $html = (string) $response->getContent();

        $outcomeAt = strpos($html, e($outcome));
        $gapAt = strpos($html, 'class="gap-item');
        $this->assertNotFalse($outcomeAt, 'The outcome is on the gap page.');
        $this->assertNotFalse($gapAt, 'The gap lists at least one requirement.');
        $this->assertLessThan($gapAt, $outcomeAt);
        $this->assertMatchesRegularExpression('/class="btn btn-primary">\s*Build my path\s*</', $html);

        return $response;
    }
}
