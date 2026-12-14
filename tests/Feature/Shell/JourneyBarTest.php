<?php

declare(strict_types=1);

namespace Tests\Feature\Shell;

use App\Enums\GoalStatus;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\LearningPath;
use App\Models\LearningStep;
use Database\Seeders\SkillCatalogSeeder;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The 4-step journey bar, plus the shared components the V2 pages build on.
 */
class JourneyBarTest extends TestCase
{
    use RefreshDatabase;

    private const LABELS = ['1. Profile', '2. Goal', '3. Skill Gap', '4. Learning Path'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_no_journey_bar_without_a_learner(): void
    {
        $page = $this->get(route('learners.index'))->assertOk()->getContent();

        $this->assertCount(0, $this->journeyBars((string) $page));
    }

    public function test_new_learner_is_on_profile_stage(): void
    {
        $this->selectLearner(Learner::factory()->create());

        $stages = $this->stages((string) $this->get('/')->assertOk()->getContent());

        $this->assertSame(self::LABELS, array_column($stages, 'label'));
        $this->assertSame([true, false, false, false], array_column($stages, 'current'));
        $this->assertSame([false, false, false, false], array_column($stages, 'done'));
        $this->assertSame(
            [route('profile.show'), route('goals.create'), null, null],
            array_column($stages, 'href'),
        );
    }

    public function test_stage_follows_the_viewed_page(): void
    {
        $learner = $this->learnerWithSkill();
        $goal = $this->goalWithPath($learner);
        $this->selectLearner($learner);

        $pages = [
            route('profile.show') => '1. Profile',
            route('goals.create') => '2. Goal',
            route('goals.outcome', $goal) => '2. Goal',
            route('goals.edit', $goal) => '2. Goal',
            route('gap.show', $goal) => '3. Skill Gap',
            route('path.show', $goal) => '4. Learning Path',
        ];

        foreach ($pages as $url => $label) {
            $stages = $this->stages((string) $this->get($url)->assertOk()->getContent());

            $this->assertSame([$label], $this->currentLabels($stages), $url);
            $this->assertSame([true, true, true, true], array_column($stages, 'done'), $url);
        }
    }

    public function test_other_pages_mark_the_first_stage_not_done(): void
    {
        $learner = $this->learnerWithSkill();
        $goal = Goal::factory()->for($learner)->create();
        $this->selectLearner($learner);

        $stages = $this->stages((string) $this->get('/')->assertOk()->getContent());
        $this->assertSame(['3. Skill Gap'], $this->currentLabels($stages));
        $this->assertSame([true, true, false, false], array_column($stages, 'done'));

        $this->requirement($goal);

        $stages = $this->stages((string) $this->get('/')->assertOk()->getContent());
        $this->assertSame(['4. Learning Path'], $this->currentLabels($stages));
        $this->assertSame([true, true, true, false], array_column($stages, 'done'));
    }

    public function test_no_stage_is_current_on_other_pages_when_all_are_done(): void
    {
        $learner = $this->learnerWithSkill();
        $this->goalWithPath($learner);
        $this->selectLearner($learner);

        $stages = $this->stages((string) $this->get('/')->assertOk()->getContent());

        $this->assertSame(self::LABELS, array_column($stages, 'label'));
        $this->assertSame([], $this->currentLabels($stages));
    }

    public function test_viewed_goal_wins_over_current_goal(): void
    {
        $learner = $this->learnerWithSkill();
        $older = $this->goalWithPath($learner, ['created_at' => now()->subDay()]);
        $newer = $this->goalWithPath($learner);
        $this->selectLearner($learner);

        $this->assertSame($newer->id, $learner->currentGoal()?->id);

        $stages = $this->stages((string) $this->get(route('gap.show', $older))->assertOk()->getContent());

        $this->assertSame(
            [route('profile.show'), route('goals.outcome', $older), route('gap.show', $older), route('path.show', $older)],
            array_column($stages, 'href'),
        );
    }

    public function test_other_learners_goal_id_is_ignored(): void
    {
        $learner = $this->learnerWithSkill();
        $own = Goal::factory()->for($learner)->create();
        $theirs = $this->goalWithPath(Learner::factory()->create());
        $this->selectLearner($learner);

        $this->get(route('gap.show', $theirs))
            ->assertNotFound()
            ->assertDontSee(route('path.show', $theirs));

        // The 404 page has no layout, so render the bar on a route that carries the foreign id.
        Route::middleware('web')->get('/journey-probe/{goal}', fn (): string => Blade::render('<x-journey-bar />'));

        $stages = $this->stages((string) $this->get('/journey-probe/'.$theirs->id)->assertOk()->getContent());

        $this->assertSame(
            [route('profile.show'), route('goals.outcome', $own), route('gap.show', $own), route('path.show', $own)],
            array_column($stages, 'href'),
        );
        $this->assertSame([true, true, false, false], array_column($stages, 'done'));
    }

    public function test_progress_bar_shows_counts_and_time_left(): void
    {
        $this->blade('<x-progress-bar :completed="1" :total="4" :remaining-minutes="35" class="extra" />')
            ->assertSee('role="progressbar"', false)
            ->assertSee('aria-valuemin="0"', false)
            ->assertSee('aria-valuemax="4"', false)
            ->assertSee('aria-valuenow="1"', false)
            ->assertSee('width: 25%', false)
            ->assertSee('extra')
            ->assertSee('1 of 4 done')
            ->assertSee('35 min left');
    }

    public function test_progress_bar_label_replaces_the_count_line(): void
    {
        $this->blade('<x-progress-bar :completed="2" :total="2" :remaining-minutes="0" label="Path completed" />')
            ->assertSee('Path completed')
            ->assertDontSee('2 of 2 done</', false)
            ->assertSee('width: 100%', false)
            ->assertSee('0 min left');
    }

    public function test_progress_bar_with_no_steps_is_empty(): void
    {
        $this->blade('<x-progress-bar :completed="0" :total="0" :remaining-minutes="0" />')
            ->assertSee('width: 0%', false)
            ->assertSee('0 of 0 done');
    }

    private function selectLearner(Learner $learner): void
    {
        $this->post(route('learners.switch', $learner))->assertRedirect();
    }

    private function learnerWithSkill(): Learner
    {
        $learner = Learner::factory()->create();
        LearnerSkill::factory()->for($learner)->create(['skill_id' => null, 'custom_name' => 'Shell scripting']);

        return $learner;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function goalWithPath(Learner $learner, array $attributes = []): Goal
    {
        $goal = Goal::factory()->for($learner)->create(['status' => GoalStatus::Active, ...$attributes]);
        $this->requirement($goal);
        $path = LearningPath::factory()->for($goal)->create();
        LearningStep::factory()->for($path, 'path')->create();

        return $goal;
    }

    private function requirement(Goal $goal): void
    {
        GoalRequirement::factory()->for($goal)->create(['skill_id' => null, 'custom_skill_name' => 'Shell scripting']);
    }

    /**
     * @return list<DOMElement>
     */
    private function journeyBars(string $html): array
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $bars = (new DOMXPath($document))->query('//nav[contains(concat(" ", @class, " "), " journey-bar ")]');
        $this->assertNotFalse($bars);

        return array_values(array_filter(iterator_to_array($bars), fn (mixed $bar): bool => $bar instanceof DOMElement));
    }

    /**
     * The journey bar's stages in page order; empty when the page has no bar.
     *
     * @return list<array{label: string, current: bool, done: bool, href: ?string}>
     */
    private function stages(string $html): array
    {
        $stages = [];
        foreach ($this->journeyBars($html) as $bar) {
            foreach ($bar->getElementsByTagName('li') as $item) {
                $target = $item->getElementsByTagName('a')->item(0) ?? $item->getElementsByTagName('span')->item(0);
                $this->assertInstanceOf(DOMElement::class, $target);

                $stages[] = [
                    'label' => trim($target->textContent),
                    'current' => $target->getAttribute('aria-current') === 'step',
                    'done' => in_array('is-done', explode(' ', $item->getAttribute('class')), true),
                    'href' => $target->tagName === 'a' ? $target->getAttribute('href') : null,
                ];
            }
        }

        return $stages;
    }

    /**
     * @param  list<array{label: string, current: bool, done: bool, href: ?string}>  $stages
     * @return list<string>
     */
    private function currentLabels(array $stages): array
    {
        return array_column(array_values(array_filter($stages, fn (array $stage): bool => $stage['current'])), 'label');
    }
}
