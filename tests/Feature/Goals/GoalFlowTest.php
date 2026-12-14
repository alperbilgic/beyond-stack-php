<?php

declare(strict_types=1);

namespace Tests\Feature\Goals;

use App\Data\GoalInterpretationResult;
use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Enums\GoalType;
use App\Enums\InterpretationMode;
use App\Enums\RequirementSource;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\LearningPath;
use App\Models\Skill;
use App\Services\Llm\LlmOutageSwitch;
use App\Support\CurrentLearner;
use Database\Seeders\SkillCatalogSeeder;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class GoalFlowTest extends TestCase
{
    use RefreshDatabase;

    private const LARAVEL_SUGGESTION = 'Build a Laravel API that lists tasks and accepts a new task.';

    private const CONCRETE_GOAL = 'Build a Laravel API that lists tasks';

    private const UNAVAILABLE = 'The AI assistant is unavailable. Your text is kept: write the outcome and choose the skills yourself.';

    private const BASIC_LABEL = 'Basic suggestion (LLM unavailable)';

    private Learner $learner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);

        $this->learner = Learner::factory()->create();
        $this->withSession([CurrentLearner::SESSION_KEY => $this->learner->id]);
    }

    public function test_create_page_has_two_actions(): void
    {
        $response = $this->get(route('goals.create'))->assertOk();
        $html = (string) $response->getContent();

        $this->assertMatchesRegularExpression('/class="btn btn-primary">\s*Choose skills I want to learn\s*</', $html);
        $this->assertMatchesRegularExpression('/class="btn btn-secondary">\s*Describe my goal\s*</', $html);

        $skills = Skill::query()->where('is_catalog', true)->get();
        $this->assertNotEmpty($skills);

        foreach ($skills as $skill) {
            $response->assertSee('name="known_skill_ids[]" value="'.$skill->id.'"', false);
            $response->assertSee('name="target_skill_ids[]" value="'.$skill->id.'"', false);
        }

        $response->assertSee('I know this');
        $response->assertSee('I want to learn this');
    }

    public function test_profile_known_and_target_skills_are_prechecked(): void
    {
        $php = $this->skill('PHP');
        $laravel = $this->skill('Laravel');
        $this->post(route('profile.skills.store'), [
            'skill_id' => $php->id,
            'intent' => SkillIntent::Known->value,
            'level' => SkillLevel::WorkIndependently->value,
        ])->assertSessionHasNoErrors();
        $this->post(route('profile.skills.store'), [
            'skill_id' => $laravel->id,
            'intent' => SkillIntent::Target->value,
            'level' => SkillLevel::Unknown->value,
        ])->assertSessionHasNoErrors();

        $response = $this->get(route('goals.create'))->assertOk();

        $this->assertSame([$php->id], $this->checkedIds($response, 'known_skill_ids[]'));
        $this->assertSame([$laravel->id], $this->checkedIds($response, 'target_skill_ids[]'));
        $this->assertEqualsCanonicalizing([$php->id, $laravel->id], $this->badgedIds($response));
        $response->assertSee('1 known selected · 1 to learn');
    }

    public function test_custom_profile_skills_are_ignored(): void
    {
        LearnerSkill::factory()->create([
            'learner_id' => $this->learner->id,
            'skill_id' => null,
            'custom_name' => 'Quilting',
        ]);

        $response = $this->get(route('goals.create'))->assertOk();

        $this->assertSame([], $this->checkedIds($response, 'known_skill_ids[]'));
        $this->assertSame([], $this->checkedIds($response, 'target_skill_ids[]'));
        $this->assertSame([], $this->badgedIds($response));
    }

    public function test_cleared_target_group_stays_cleared_after_failed_catalog_submit(): void
    {
        $php = $this->skill('PHP');
        $laravel = $this->skill('Laravel');
        $this->profileSkill($laravel, SkillIntent::Target);

        $response = $this->submitCatalog(['known_skill_ids' => [(string) $php->id]]);

        $response->assertSee('Please fix the following');
        $this->assertSame([], $this->checkedIds($response, 'target_skill_ids[]'));
        $this->assertSame([$php->id], $this->checkedIds($response, 'known_skill_ids[]'));
        $this->assertSame([$laravel->id], $this->badgedIds($response));
    }

    public function test_cleared_known_group_stays_cleared_after_failed_catalog_submit(): void
    {
        $this->profileSkill($this->skill('PHP'), SkillIntent::Known);

        $response = $this->submitCatalog(['target_skill_ids' => ['999999']]);

        $response->assertSee('Please fix the following');
        $this->assertSame([], $this->checkedIds($response, 'known_skill_ids[]'));
        $this->assertSame([], $this->checkedIds($response, 'target_skill_ids[]'));
    }

    public function test_malformed_ids_on_failed_catalog_submit_are_ignored(): void
    {
        $response = $this->submitCatalog([
            'known_skill_ids' => ['abc', '999999', '5', '5', ['4'], '', '-1'],
            'target_skill_ids' => '4',
        ]);

        $response->assertSee('Please fix the following');
        $this->assertSame([5], $this->checkedIds($response, 'known_skill_ids[]'));
        $this->assertSame([], $this->checkedIds($response, 'target_skill_ids[]'));
        $response->assertSee('1 known selected · 0 to learn');
    }

    public function test_failed_description_submit_keeps_profile_defaults(): void
    {
        $php = $this->skill('PHP');
        $laravel = $this->skill('Laravel');
        $this->profileSkill($php, SkillIntent::Known);
        $this->profileSkill($laravel, SkillIntent::Target);

        $response = $this->from(route('goals.create'))
            ->followingRedirects()
            ->post(route('goals.store-description'), ['description' => ''])
            ->assertOk()
            ->assertSee('Please fix the following');

        $this->assertSame([$php->id], $this->checkedIds($response, 'known_skill_ids[]'));
        $this->assertSame([$laravel->id], $this->checkedIds($response, 'target_skill_ids[]'));
    }

    public function test_switching_learner_updates_defaults(): void
    {
        $php = $this->skill('PHP');
        $laravel = $this->skill('Laravel');
        $this->profileSkill($php, SkillIntent::Known);
        $other = Learner::factory()->create();
        LearnerSkill::factory()->create([
            'learner_id' => $other->id,
            'skill_id' => $laravel->id,
            'intent' => SkillIntent::Known,
        ]);

        $response = $this->get(route('goals.create'))->assertOk();
        $this->assertSame([$php->id], $this->checkedIds($response, 'known_skill_ids[]'));

        $this->post(route('learners.switch', $other));

        $response = $this->get(route('goals.create'))->assertOk();
        $this->assertSame([$laravel->id], $this->checkedIds($response, 'known_skill_ids[]'));
        $this->assertSame([$laravel->id], $this->badgedIds($response));
    }

    public function test_skill_can_be_marked_known_and_to_learn(): void
    {
        $php = $this->skill('PHP');
        $this->profileSkill($php, SkillIntent::Known);
        $this->profileSkill($php, SkillIntent::Target);

        $response = $this->get(route('goals.create'))->assertOk();
        $this->assertSame([$php->id], $this->checkedIds($response, 'known_skill_ids[]'));
        $this->assertSame([$php->id], $this->checkedIds($response, 'target_skill_ids[]'));
        $this->assertSame([$php->id], $this->badgedIds($response));

        $this->post(route('goals.store-skills'), [
            'goal_form' => 'catalog',
            'known_skill_ids' => [$php->id],
            'target_skill_ids' => [$php->id],
        ])->assertSessionHasNoErrors();

        $this->assertSame([$php->id], $this->targetSkillIds($this->learner->goals()->sole()));
        $this->assertSame(2, $this->learner->skills()->count());
    }

    public function test_unchecking_never_changes_the_profile(): void
    {
        $php = $this->skill('PHP');
        $laravel = $this->skill('Laravel');
        $known = $this->profileSkill($php, SkillIntent::Known, SkillLevel::GuideOthers, 'Taught a PHP workshop');
        $target = $this->profileSkill($laravel, SkillIntent::Target);

        $this->post(route('goals.store-skills'), [
            'goal_form' => 'catalog',
            'target_skill_ids' => [$this->skill('SQL')->id],
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, $this->learner->skills()->count());
        $this->assertSame(SkillLevel::GuideOthers, $known->refresh()->level);
        $this->assertSame('Taught a PHP workshop', $known->evidence_note);
        $this->assertSame(SkillIntent::Target, $target->refresh()->intent);
    }

    public function test_picker_has_filters_and_profile_link(): void
    {
        $response = $this->get(route('goals.create'))
            ->assertOk()
            ->assertSee('Filter skills by name...')
            ->assertSee('No skills match your filter.')
            ->assertSee('Unchecking a skill only affects this goal.')
            ->assertSee('href="'.route('profile.show').'"', false)
            ->assertSee('0 known selected · 0 to learn');
        $xpath = $this->xpath($response);

        foreach (['All', 'From profile', 'To learn'] as $filter) {
            $this->assertSame(
                1,
                $this->nodeCount($xpath, '//button[@type="button" and normalize-space()="'.$filter.'"]'),
                $filter,
            );
        }

        $marker = '//input[@type="hidden" and @name="goal_form" and @value="catalog"]';
        $this->assertSame(1, $this->nodeCount($xpath, $marker));
        $this->assertSame(1, $this->nodeCount($xpath, '//form[@action="'.route('goals.store-skills').'"]'.$marker));
    }

    public function test_goal_pages_need_a_selected_learner(): void
    {
        $this->flushSession();

        $this->get(route('goals.create'))->assertRedirect(route('learners.index'));
        $this->post(route('goals.store-description'), ['description' => self::CONCRETE_GOAL])
            ->assertRedirect(route('learners.index'));
        $this->assertSame(0, Goal::query()->count());
    }

    public function test_choose_laravel_then_edit_outcome(): void
    {
        $this->withoutGapRoute();

        $response = $this->post(route('goals.store-skills'), ['target_skill_ids' => [4]]);

        $goal = $this->learner->goals()->sole();
        $response->assertRedirect(route('goals.outcome', $goal));

        $this->get(route('goals.outcome', $goal))
            ->assertOk()
            ->assertSee('name="outcome"', false)
            ->assertSee('>'.self::LARAVEL_SUGGESTION.'</textarea>', false)
            ->assertSee(self::BASIC_LABEL)
            ->assertSee('Laravel');

        $this->put(route('goals.outcome.update', $goal), [
            'outcome' => 'Build a Laravel API that lists my books.',
            'scope_notes' => 'No frontend.',
        ])
            ->assertRedirect(route('goals.outcome', $goal))
            ->assertSessionHas('status', 'Outcome saved');

        $goal->refresh();
        $this->assertSame('Build a Laravel API that lists my books.', $goal->agreed_outcome);
        $this->assertSame('No frontend.', $goal->scope_notes);
        $this->assertSame([4], $this->targetSkillIds($goal));

        // The text is now the learner's own, so it is no longer a suggestion.
        $this->get(route('goals.outcome', $goal))->assertDontSee(self::BASIC_LABEL);
    }

    public function test_saving_the_outcome_continues_to_the_gap_when_it_exists(): void
    {
        $this->withGapRoute();
        $this->post(route('goals.store-skills'), ['target_skill_ids' => [4]]);
        $goal = $this->learner->goals()->sole();

        $this->put(route('goals.outcome.update', $goal), ['outcome' => 'Build a Laravel API that lists my books.'])
            ->assertRedirect(route('gap.show', $goal));

        $this->assertSame('Build a Laravel API that lists my books.', $goal->refresh()->agreed_outcome);
    }

    public function test_known_skills_are_recorded_with_the_targets(): void
    {
        $php = Skill::query()->where('name', 'PHP')->firstOrFail();

        $this->post(route('goals.store-skills'), [
            'target_skill_ids' => [4],
            'known_skill_ids' => [$php->id],
        ])->assertSessionHasNoErrors();

        $known = $this->learner->skills()->where('intent', SkillIntent::Known)->sole();
        $this->assertSame($php->id, $known->skill_id);
    }

    public function test_concrete_description_skips_outcome_page(): void
    {
        $this->withGapRoute();

        $response = $this->post(route('goals.store-description'), ['description' => self::CONCRETE_GOAL]);

        $goal = $this->learner->goals()->sole();
        $response->assertRedirect(route('gap.show', $goal));
        $this->assertSame(self::CONCRETE_GOAL, $goal->agreed_outcome);
    }

    public function test_concrete_description_shows_the_outcome_page_while_the_gap_page_is_missing(): void
    {
        $this->withoutGapRoute();

        $response = $this->post(route('goals.store-description'), ['description' => self::CONCRETE_GOAL]);

        $response->assertRedirect(route('goals.outcome', $this->learner->goals()->sole()));
    }

    public function test_broad_description_goes_to_the_outcome_page(): void
    {
        $this->withGapRoute();

        $response = $this->post(route('goals.store-description'), ['description' => 'I want to learn Laravel']);

        $response->assertRedirect(route('goals.outcome', $this->learner->goals()->sole()));
    }

    public function test_llm_outage_shows_manual_route(): void
    {
        config(['llm.enabled' => true]);
        Http::fake();
        $this->withSession([LlmOutageSwitch::SESSION_KEY => true]);

        $this->post(route('goals.store-description'), ['description' => 'I want to learn Laravel']);
        $goal = $this->learner->goals()->sole();

        $response = $this->get(route('goals.outcome', $goal))
            ->assertOk()
            ->assertSee(self::UNAVAILABLE)
            ->assertSee('I want to learn Laravel')
            ->assertSee(self::BASIC_LABEL)
            ->assertSee('name="outcome"', false)
            ->assertSee('name="target_skill_ids[]" value="4" checked', false);
        $this->assertStringNotContainsString('disabled', (string) $response->getContent());
        $this->assertStringNotContainsString('readonly', (string) $response->getContent());
        Http::assertNothingSent();
    }

    public function test_unrecognized_goal_is_manual_without_a_suggestion_label(): void
    {
        $this->post(route('goals.store-description'), ['description' => 'Grow better tomatoes']);
        $goal = $this->learner->goals()->sole();

        $this->get(route('goals.outcome', $goal))
            ->assertOk()
            ->assertSee(self::UNAVAILABLE)
            ->assertSee('Grow better tomatoes')
            ->assertDontSee(self::BASIC_LABEL)
            ->assertSee('name="target_skill_ids[]" value="4"', false);
    }

    public function test_manual_route_saves_the_picked_skills(): void
    {
        $sql = Skill::query()->where('name', 'SQL')->firstOrFail();
        $php = Skill::query()->where('name', 'PHP')->firstOrFail();
        $this->post(route('goals.store-description'), ['description' => 'I want to learn Laravel']);
        $goal = $this->learner->goals()->sole();
        $outcomeRow = GoalRequirement::factory()->create([
            'goal_id' => $goal->id,
            'skill_id' => $php->id,
            'capability_key' => 'laravel:list-endpoint',
            'source' => RequirementSource::Outcome,
        ]);

        $this->put(route('goals.outcome.update', $goal), [
            'outcome' => 'Store tasks and list them.',
            'choose_skills' => '1',
            'target_skill_ids' => [$sql->id],
        ])->assertSessionHasNoErrors();

        $this->assertSame([$sql->id], $this->targetSkillIds($goal));
        $added = $goal->requirements()->where('skill_id', $sql->id)->sole();
        $this->assertSame('skill:sql', $added->capability_key);
        $this->assertSame(GapStatus::NeedsPractice, $added->gap_status);
        $this->assertModelExists($outcomeRow);

        // Unticking every skill removes the targets and nothing else.
        $this->put(route('goals.outcome.update', $goal), [
            'outcome' => 'Store tasks and list them.',
            'choose_skills' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertSame([], $this->targetSkillIds($goal));
        $this->assertModelExists($outcomeRow);
    }

    public function test_llm_interpretation_shows_no_fallback_notice_even_without_an_outcome(): void
    {
        FakeLlmClient::bind()->willInterpret(new GoalInterpretationResult(
            rawGoal: 'Get better at backend work',
            suggestedOutcome: null,
            goalType: GoalType::Stack,
            targetSkillIds: [4],
            isConcrete: false,
            scopeNotes: null,
            mode: InterpretationMode::Llm,
            fallbackReason: null,
        ));

        $this->post(route('goals.store-description'), ['description' => 'Get better at backend work']);
        $goal = $this->learner->goals()->sole();
        $this->assertNull($goal->agreed_outcome);

        $this->get(route('goals.outcome', $goal))
            ->assertOk()
            ->assertSee('Get better at backend work')
            ->assertSee('></textarea>', false)
            ->assertSee('Laravel')
            ->assertDontSee(self::UNAVAILABLE)
            ->assertDontSee(self::BASIC_LABEL);
    }

    public function test_reopen_goal_shows_original_and_outcome(): void
    {
        $this->post(route('goals.store-description'), ['description' => 'I want to learn Laravel']);
        $goal = $this->learner->goals()->sole();
        $this->put(route('goals.outcome.update', $goal), [
            'outcome' => 'Ship a small booking API in Laravel.',
            'scope_notes' => 'Authentication comes later.',
        ]);

        $this->flushSession();
        $this->withSession([CurrentLearner::SESSION_KEY => $this->learner->id]);

        $this->get(route('goals.outcome', $goal))
            ->assertOk()
            ->assertSee('I want to learn Laravel')
            ->assertSee('Ship a small booking API in Laravel.')
            ->assertSee('Authentication comes later.');
    }

    public function test_other_learners_goal_is_404(): void
    {
        $other = Learner::factory()->create();
        $goal = Goal::factory()->create(['learner_id' => $other->id, 'agreed_outcome' => 'Private outcome']);

        $this->get(route('goals.outcome', $goal))->assertNotFound();
        $this->put(route('goals.outcome.update', $goal), ['outcome' => 'Taken over'])->assertNotFound();
        $this->put(route('goals.outcome.update', $goal), ['outcome' => ''])->assertNotFound();
        $this->get('/goals/99999999999999999999/outcome')->assertNotFound();

        $this->assertSame('Private outcome', $goal->refresh()->agreed_outcome);
    }

    public function test_empty_inputs_fail_validation(): void
    {
        $this->post(route('goals.store-skills'), [])->assertSessionHasErrors('target_skill_ids');
        $this->post(route('goals.store-skills'), ['known_skill_ids' => [4]])->assertSessionHasErrors('target_skill_ids');
        $this->post(route('goals.store-skills'), ['target_skill_ids' => [999999]])->assertSessionHasErrors('target_skill_ids.0');
        $this->post(route('goals.store-description'), ['description' => '   '])->assertSessionHasErrors('description');

        $this->assertSame(0, Goal::query()->count());
        $this->assertSame(0, $this->learner->skills()->count());

        $goal = Goal::factory()->create(['learner_id' => $this->learner->id, 'agreed_outcome' => 'Kept']);

        $this->put(route('goals.outcome.update', $goal), ['outcome' => ''])->assertSessionHasErrors('outcome');
        $this->put(route('goals.outcome.update', $goal), ['outcome' => str_repeat('a', 501)])
            ->assertSessionHasErrors('outcome');
        $this->assertSame('Kept', $goal->refresh()->agreed_outcome);

        $this->put(route('goals.outcome.update', $goal), ['outcome' => str_repeat('a', 500)])
            ->assertSessionHasNoErrors();
    }

    public function test_established_goals_stay_readable_but_cannot_be_changed_here(): void
    {
        $this->withGapRoute();
        $sql = Skill::query()->where('name', 'SQL')->firstOrFail();
        $active = Goal::factory()->create([
            'learner_id' => $this->learner->id,
            'agreed_outcome' => 'Active outcome',
            'status' => GoalStatus::Active,
            'fallback_reason' => 'disabled',
        ]);
        $withPath = Goal::factory()->create(['learner_id' => $this->learner->id, 'agreed_outcome' => 'Path outcome']);
        LearningPath::factory()->create(['goal_id' => $withPath->id]);

        foreach ([$active, $withPath] as $goal) {
            $target = GoalRequirement::factory()->create([
                'goal_id' => $goal->id,
                'source' => RequirementSource::Target,
            ]);
            $outcome = $goal->agreed_outcome;

            $this->get(route('goals.outcome', $goal))
                ->assertOk()
                ->assertSee($goal->raw_input)
                ->assertSee($outcome)
                ->assertDontSee('name="outcome"', false)
                ->assertDontSee('name="target_skill_ids[]"', false);

            $this->put(route('goals.outcome.update', $goal), [
                'outcome' => 'Rewritten',
                'choose_skills' => '1',
                'target_skill_ids' => [$sql->id],
            ])
                ->assertRedirect(route(Route::has('goals.edit') ? 'goals.edit' : 'goals.outcome', $goal))
                ->assertSessionHas('status', 'This goal is already under way, so its outcome cannot be changed here.');

            $this->assertSame($outcome, $goal->refresh()->agreed_outcome);
            $this->assertSame([$target->id], $goal->requirements()->pluck('id')->all());
        }
    }

    public function test_the_interpretation_decides_whether_the_outcome_page_is_skipped(): void
    {
        $this->withGapRoute();
        $llm = FakeLlmClient::bind();

        // The library alone would call this concrete; the interpretation does not.
        $llm->willInterpret($this->interpretation('Learn to build APIs', 'Build one endpoint that returns tasks.', false));
        $this->post(route('goals.store-description'), ['description' => 'Learn to build APIs'])
            ->assertRedirect(route('goals.outcome', $this->learner->goals()->latest('id')->firstOrFail()));

        // Concrete and reworded, outside what the library knows.
        $llm->willInterpret($this->interpretation('A tomato watering timer', 'Ship a tomato watering timer.', true));
        $response = $this->post(route('goals.store-description'), ['description' => 'A tomato watering timer']);
        $response->assertRedirect(route('gap.show', $this->learner->goals()->latest('id')->firstOrFail()));
        $response->assertSessionMissing('status');
    }

    public function test_concrete_goal_during_an_outage_announces_the_fallback_on_the_gap_page(): void
    {
        $this->withGapRoute();
        $this->withSession([LlmOutageSwitch::SESSION_KEY => true]);

        $response = $this->post(route('goals.store-description'), ['description' => self::CONCRETE_GOAL]);
        $goal = $this->learner->goals()->sole();
        $editor = route('goals.outcome', $goal, false);

        $response->assertRedirect(route('gap.show', $goal))
            ->assertSessionHas('status', self::UNAVAILABLE.' Do that at '.$editor);

        $this->get($editor)
            ->assertOk()
            ->assertSee('name="outcome"', false)
            ->assertSee('name="target_skill_ids[]"', false);
    }

    public function test_array_input_is_rejected_and_the_forms_still_render(): void
    {
        $goal = Goal::factory()->create(['learner_id' => $this->learner->id, 'agreed_outcome' => 'Saved outcome']);

        $this->from(route('goals.outcome', $goal))
            ->followingRedirects()
            ->put(route('goals.outcome.update', $goal), ['outcome' => ['x'], 'scope_notes' => ['y']])
            ->assertOk()
            ->assertSee('Please fix the following')
            ->assertSee('>Saved outcome</textarea>', false);

        $this->from(route('goals.create'))
            ->followingRedirects()
            ->post(route('goals.store-description'), ['description' => ['x']])
            ->assertOk()
            ->assertSee('Please fix the following')
            ->assertSee('required></textarea>', false);
    }

    public function test_cleared_fields_stay_empty_after_a_validation_error(): void
    {
        $goal = Goal::factory()->create([
            'learner_id' => $this->learner->id,
            'agreed_outcome' => 'Saved outcome',
            'scope_notes' => 'Saved notes',
        ]);

        // Cleared notes, and an outcome that fails validation.
        $this->from(route('goals.outcome', $goal))
            ->followingRedirects()
            ->put(route('goals.outcome.update', $goal), ['outcome' => str_repeat('a', 501), 'scope_notes' => ''])
            ->assertOk()
            ->assertSee('Please fix the following')
            ->assertSee('maxlength="2000"></textarea>', false)
            ->assertDontSee('Saved notes');

        $this->from(route('goals.outcome', $goal))
            ->followingRedirects()
            ->put(route('goals.outcome.update', $goal), ['outcome' => '', 'scope_notes' => 'Edited notes'])
            ->assertOk()
            ->assertSee('required></textarea>', false)
            ->assertSee('>Edited notes</textarea>', false)
            ->assertDontSee('Saved outcome</textarea>', false);

        $this->assertSame('Saved notes', $goal->refresh()->scope_notes);
    }

    private function skill(string $name): Skill
    {
        return Skill::query()->where('name', $name)->firstOrFail();
    }

    private function profileSkill(
        Skill $skill,
        SkillIntent $intent,
        SkillLevel $level = SkillLevel::Unknown,
        ?string $evidence = null,
    ): LearnerSkill {
        return LearnerSkill::factory()->create([
            'learner_id' => $this->learner->id,
            'skill_id' => $skill->id,
            'intent' => $intent,
            'level' => $level,
            'evidence_note' => $evidence,
        ]);
    }

    /**
     * Submits the catalog form with input that fails validation and returns the
     * page the learner is sent back to.
     *
     * @param  array<string, mixed>  $input
     * @return TestResponse<Response>
     */
    private function submitCatalog(array $input): TestResponse
    {
        return $this->from(route('goals.create'))
            ->followingRedirects()
            ->post(route('goals.store-skills'), ['goal_form' => 'catalog'] + $input)
            ->assertOk();
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function xpath(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadHTML((string) $response->getContent(), LIBXML_NOERROR);

        return new DOMXPath($document);
    }

    private function nodeCount(DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);
        $this->assertNotFalse($nodes);

        return $nodes->length;
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return list<int>
     */
    private function checkedIds(TestResponse $response, string $field): array
    {
        $ids = [];

        foreach ($this->xpath($response)->query('//input[@name="'.$field.'" and @checked]') ?: [] as $input) {
            $this->assertInstanceOf(DOMElement::class, $input);
            $ids[] = (int) $input->getAttribute('value');
        }

        return $ids;
    }

    /**
     * Skill ids of the rows that carry the "From profile" badge.
     *
     * @param  TestResponse<Response>  $response
     * @return list<int>
     */
    private function badgedIds(TestResponse $response): array
    {
        $ids = [];
        $query = '//tr[.//span[normalize-space()="From profile"]]//input[@name="known_skill_ids[]"]';

        foreach ($this->xpath($response)->query($query) ?: [] as $input) {
            $this->assertInstanceOf(DOMElement::class, $input);
            $ids[] = (int) $input->getAttribute('value');
        }

        return $ids;
    }

    private function interpretation(string $raw, string $outcome, bool $isConcrete): GoalInterpretationResult
    {
        return new GoalInterpretationResult(
            rawGoal: $raw,
            suggestedOutcome: $outcome,
            goalType: GoalType::Project,
            targetSkillIds: [],
            isConcrete: $isConcrete,
            scopeNotes: null,
            mode: InterpretationMode::Llm,
            fallbackReason: null,
        );
    }

    /**
     * @return list<int>
     */
    private function targetSkillIds(Goal $goal): array
    {
        return $goal->requirements()
            ->where('source', RequirementSource::Target)
            ->orderBy('skill_id')
            ->pluck('skill_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * gap.show belongs to GAP Task 3; a stand-in covers it until then.
     */
    private function withGapRoute(): void
    {
        if (Route::has('gap.show')) {
            return;
        }

        Route::get('/goals/{goal}/gap', static fn (): string => 'gap')->name('gap.show');
        Route::getRoutes()->refreshNameLookups();
    }

    private function withoutGapRoute(): void
    {
        $routes = new RouteCollection;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->getName() !== 'gap.show') {
                $routes->add($route);
            }
        }

        Route::setRoutes($routes);
    }
}
