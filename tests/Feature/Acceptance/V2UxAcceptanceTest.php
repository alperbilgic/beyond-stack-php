<?php

declare(strict_types=1);

namespace Tests\Feature\Acceptance;

use App\Data\GapItem;
use App\Data\PlannedStep;
use App\Enums\GapStatus;
use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;
use App\Enums\SkillIntent;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\LearningPath;
use App\Models\LearningStep;
use App\Models\Skill;
use App\Services\Gap\GapService;
use App\Support\CurrentLearner;
use Database\Seeders\LearnerSeeder;
use Database\Seeders\SkillCatalogSeeder;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

/**
 * The V2 checklist (docs/v2-ux-spec.md §7) end to end: guided steps in both
 * LLM modes, target-first framing, the pre-checked goal picker, the journey
 * bar and self-contained pages. The browser pass and the submission gates of
 * that checklist are run outside PHPUnit.
 */
final class V2UxAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private const TASK_API = 'Build a Laravel API that lists tasks and accepts a new task.';

    private const AUTH_API = 'Build a Laravel API that lists tasks and accepts a new task with authentication.';

    private const FULL_API = 'Build a Laravel API that stores tasks in a database, lists them and accepts a new task with authentication.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
        $this->seed(LearnerSeeder::class);
        Http::preventStrayRequests();
    }

    public function test_guided_steps_in_basic_mode(): void
    {
        $this->actingAsLearner('api-consumer');
        $goal = $this->describeGoal(self::TASK_API);
        $path = $this->buildPath($goal);

        $this->assertSame(PathGenerationMode::BasicFallback, $path->generation_mode);
        $this->assertSame(LlmFailureReason::Disabled->value, $path->fallback_reason);
        $this->assertGuidedSteps($path);
        $this->assertEveryStepIsRendered($goal, $path);
    }

    public function test_guided_steps_in_personalized_mode(): void
    {
        $fake = FakeLlmClient::bind();
        $this->actingAsLearner('api-consumer');
        $goal = $this->describeGoal(self::TASK_API);
        $this->get(route('gap.show', $goal))->assertOk();

        // One step per actionable requirement, with 3, 4 and 5 instructions.
        $planned = [];
        foreach (app(GapService::class)->report($goal)->actionable() as $index => $item) {
            $planned[] = $this->plannedStep($item, 3 + ($index % 3));
        }
        $this->assertGreaterThanOrEqual(3, count($planned), 'The fixture covers every allowed length.');
        $fake->willPersonalize(FakeLlmClient::steps(...$planned));

        $path = $this->buildPath($goal);

        $this->assertSame(1, $fake->calls('personalizePath'));
        $this->assertSame(PathGenerationMode::Personalized, $path->generation_mode);
        $this->assertNull($path->fallback_reason);
        $this->assertGuidedSteps($path);
        $this->assertSame(
            array_map(fn (PlannedStep $s): array => $s->instructions, $planned),
            $path->steps()->get()->map(fn (LearningStep $s): array => $s->instructionList())->all(),
        );
        $this->assertEveryStepIsRendered($goal, $path);
    }

    public function test_invalid_llm_instructions_fall_back_to_basic_path(): void
    {
        $this->actingAsLearner('api-consumer');
        $goal = $this->describeGoal(self::TASK_API);
        $this->get(route('gap.show', $goal))->assertOk();
        $items = app(GapService::class)->report($goal)->actionable();

        // The real client runs against a faked provider.
        config(['llm.enabled' => true, 'llm.base_url' => 'https://llm.test/v1', 'llm.api_key' => 'test-key']);
        $instructionCount = 6;
        Http::fake(['llm.test/*' => function () use ($items, &$instructionCount) {
            $steps = array_map(fn (GapItem $item): array => $this->plannedStep($item, $instructionCount)->toArray(), $items);

            return Http::response(['choices' => [['message' => ['content' => json_encode(
                ['steps' => $steps, 'mode' => 'personalized', 'fallbackReason' => null],
                JSON_THROW_ON_ERROR,
            )]]]]);
        }]);

        $path = $this->buildPath($goal);

        Http::assertSentCount(1);
        $this->assertSame(PathGenerationMode::BasicFallback, $path->generation_mode);
        $this->assertSame(LlmFailureReason::InvalidResponse->value, $path->fallback_reason);
        $this->assertGuidedSteps($path);
        foreach ($path->steps()->get() as $step) {
            $this->assertStringStartsNotWith('LLM ', $step->title, 'Nothing from the rejected answer is stored.');
        }
        $this->get(route('path.show', $goal))->assertOk()->assertSee('Basic path (LLM unavailable)')->assertDontSee('LLM action');

        // The same answer with five instructions is accepted, so the sixth was the fault.
        $instructionCount = 5;
        $this->get(route('revision.preview', ['goal' => $goal, 'source' => 'retry']))
            ->assertOk()
            ->assertSee('Personalized path')
            ->assertSee('LLM action 5');
    }

    public function test_legacy_step_renders_without_invented_actions(): void
    {
        $this->actingAsLearner('api-consumer');
        $goal = $this->describeGoal(self::TASK_API);
        $path = $this->buildPath($goal);
        [$done, $next, $later] = $path->steps()->get()->all();

        // Two rows as V1 stored them: no instructions, one of them completed.
        $this->post(route('steps.complete', $done))->assertRedirect(route('path.show', $goal));
        $done->refresh()->update(['instructions' => null]);
        $next->update(['instructions' => null]);

        $html = $this->page(route('path.show', $goal));
        $xpath = $this->xpath($html);

        $spotlight = '//*[@id="next-exercise"]';
        $this->assertSame($next->exercise, trim((string) $xpath->evaluate("string({$spotlight}//*[@data-step-mission])")));
        $this->assertStringContainsString(
            $next->completion_criterion,
            (string) $xpath->evaluate("string({$spotlight}//*[@data-step-criterion])"),
        );
        $this->assertCount(0, $xpath->query("{$spotlight}//ol"), 'No actions are invented for a legacy step.');
        $this->assertStringNotContainsString('data-checklist-key', $html);
        $this->assertStringNotContainsString('bs-checklist:', $html);
        $this->assertCount(0, $xpath->query('//*[@id="step-'.$done->id.'"]//ol'));
        $this->assertCount(0, $xpath->query('//*[@id="step-'.$next->id.'"]//ol'));

        // The new step beside them still shows its own.
        $this->assertSame(
            $later->instructionList(),
            $this->texts($xpath, '//*[@id="step-'.$later->id.'"]//ol/li'),
        );
    }

    public function test_revision_carries_instructions_and_keeps_credit(): void
    {
        $this->actingAsLearner('django-api-builder');
        $goal = $this->describeGoal(self::TASK_API);
        $path = $this->buildPath($goal);
        $list = $path->steps()->where('outcome_key', 'laravel:list-endpoint')->sole();
        $create = $path->steps()->where('outcome_key', 'laravel:create-endpoint')->sole();
        $generated = $create->instructionList();

        // Marked text tells what is kept from what is generated again.
        $credited = ['Credited action one.', 'Credited action two.', 'Credited action three.'];
        $list->update(['instructions' => $credited]);
        $create->update(['instructions' => ['Outdated action one.', 'Outdated action two.', 'Outdated action three.']]);
        $this->post(route('steps.complete', $list))->assertRedirect(route('path.show', $goal));
        $completedAt = $list->refresh()->completed_at?->toDateTimeString();
        $this->assertNotNull($completedAt);

        $this->put(route('goals.update', $goal), ['outcome' => self::AUTH_API])
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'goal']));
        $preview = $this->page(route('revision.preview', ['goal' => $goal, 'source' => 'goal']));
        $this->assertStringContainsString('Outdated action one.', $preview);
        $this->assertStringContainsString(e($generated[0]), $preview);

        // Instructions changed after the preview: the shown revision no longer applies.
        $create->update(['instructions' => ['Newer action one.', 'Newer action two.', 'Newer action three.']]);
        $this->applyRevision($goal, $preview)
            ->assertRedirect(route('revision.preview', ['goal' => $goal, 'source' => 'goal']));
        $this->assertSame(0, $path->steps()->where('outcome_key', 'auth:restrict-access')->count());

        $preview = $this->page(route('revision.preview', ['goal' => $goal, 'source' => 'goal']));
        $this->assertStringContainsString('Newer action one.', $preview);
        $this->applyRevision($goal, $preview)->assertRedirect(route('path.show', $goal));

        $list->refresh();
        $this->assertSame(StepStatus::Completed, $list->status);
        $this->assertSame($completedAt, $list->completed_at?->toDateTimeString());
        $this->assertSame($credited, $list->instructionList());
        $this->assertSame($generated, $create->refresh()->instructionList());
        $auth = $path->steps()->where('outcome_key', 'auth:restrict-access')->sole();
        $this->assertSame(StepStatus::Pending, $auth->status);
        $this->assertGuidedSteps($path);

        $xpath = $this->xpath($this->page(route('path.show', $goal)));
        $this->assertSame($credited, $this->texts($xpath, '//*[@id="step-'.$list->id.'"]//ol/li'));
        $this->assertSame($auth->instructionList(), $this->texts($xpath, '//*[@id="step-'.$auth->id.'"]//ol/li'));
    }

    public function test_target_first_dashboard_and_path(): void
    {
        $this->actingAsLearner('django-api-builder');
        $laravel = $this->skill('Laravel');
        $this->post(route('goals.store-skills'), ['target_skill_ids' => [$laravel->id]]);
        $goal = $this->learner('django-api-builder')->goals()->sole();
        $this->put(route('goals.outcome.update', $goal), ['outcome' => self::TASK_API])
            ->assertRedirect(route('gap.show', $goal));
        $path = $this->buildPath($goal);
        $next = $path->steps()->firstOrFail();

        $minutes = (int) $path->steps()->sum('estimated_minutes');
        $total = $path->steps()->count();

        // The dashboard: outcome, target skill, progress, next step, then the profile.
        $home = $this->page(route('home'));
        $this->assertInOrder($home, [
            self::TASK_API, 'Skills to master', 'role="progressbar"', e($next->title), 'skills in your profile',
        ]);
        $xpath = $this->xpath($home);
        $this->assertSame(['Laravel'], $this->texts($xpath, '//ul[contains(@class, "tag-list")]/li'));
        $this->assertProgressBar($xpath, $total, $minutes);
        $card = '//div['.$this->hasClass('step-next').']';
        $this->assertSame($next->title, trim((string) $xpath->evaluate("string({$card}//strong)")));
        $this->assertStringContainsString($next->exercise, (string) $xpath->evaluate("string({$card})"));
        $this->assertStringContainsString('Laravel', (string) $xpath->evaluate("string({$card})"));
        $this->assertSame(['Open path'], $this->texts($xpath, '//a[@href="'.route('path.show', $goal).'" and '.$this->hasClass('btn-primary').']'));

        // The path: the same lead, with prior experience as a short note after the exercise.
        $page = $this->page(route('path.show', $goal));
        $this->assertInOrder($page, [
            self::TASK_API, 'role="progressbar"', 'id="next-exercise"', e($next->title), 'What counted toward this goal',
        ]);
        $xpath = $this->xpath($page);
        $this->assertProgressBar($xpath, $total, $minutes);
        $spotlight = '//*[@id="next-exercise"]';
        $this->assertSame([$next->title], $this->texts($xpath, $spotlight.'//h3'));
        $this->assertContains('Laravel', $this->texts($xpath, $spotlight.'//*['.$this->hasClass('badge').']'));
        $this->assertSame(
            ['Mark complete'],
            $this->texts($xpath, $spotlight.'//form[@action="'.route('steps.complete', $next).'"]//button[@type="submit"]'),
        );
    }

    public function test_gap_page_keeps_all_four_states(): void
    {
        $this->actingAsLearner('django-api-builder');
        $goal = $this->describeGoal(self::FULL_API);
        $this->get(route('gap.show', $goal))->assertOk();
        $basics = $goal->requirements()->where('capability_key', 'http:request-basics')->sole();
        $auth = $goal->requirements()->where('capability_key', 'auth:restrict-access')->sole();
        $this->post(route('gap.clarify', [$goal, $basics->id]), ['answer' => 'skip'])->assertRedirect(route('gap.show', $goal));
        $this->post(route('gap.exclude', [$goal, $auth->id]))->assertRedirect(route('gap.show', $goal));

        $statuses = array_values(array_unique(array_map(
            fn (GapItem $item): string => $item->status->value,
            app(GapService::class)->report($goal)->items,
        )));
        $this->assertEqualsCanonicalizing(array_column(GapStatus::cases(), 'value'), $statuses);

        $html = $this->page(route('gap.show', $goal));
        $this->assertInOrder($html, [
            'id="learning-target-summary"', 'id="gap-to-practice"', 'id="gap-needs-clarification"',
            'id="gap-covered"', 'id="gap-out-of-scope"',
        ]);
        $xpath = $this->xpath($html);
        $sections = [
            'gap-to-practice' => ['laravel:list-endpoint' => 'Laravel', 'laravel:create-endpoint' => 'Laravel'],
            'gap-needs-clarification' => ['http:request-basics' => 'REST API'],
            'gap-covered' => ['sql:task-storage' => 'SQL'],
            'gap-out-of-scope' => ['auth:restrict-access' => 'JWT'],
        ];
        foreach ($sections as $section => $expected) {
            $rows = [];
            foreach ($expected as $key => $label) {
                $rows['requirement-'.$goal->requirements()->where('capability_key', $key)->sole()->id] = $label;
            }
            $shown = [];
            foreach ($xpath->query('//*[@id="'.$section.'"]//article') as $article) {
                $this->assertInstanceOf(DOMElement::class, $article);
                $shown[$article->getAttribute('id')] = trim((string) $xpath->evaluate('string(.//h3)', $article));
            }
            $this->assertEqualsCanonicalizing(array_keys($rows), array_keys($shown), $section);
            foreach ($rows as $row => $label) {
                $this->assertSame($label, $shown[$row], $section);
            }
        }
        $restore = route('gap.restore', [$goal, $auth->id]);
        $button = '//*[@id="requirement-'.$auth->id.'"]//form[@action="'.$restore.'"]//button';
        $this->assertSame(['Restore'], $this->texts($xpath, '//*[@id="gap-out-of-scope"]'.$button));

        $this->post($restore)->assertRedirect(route('gap.show', $goal));
        $this->assertStringNotContainsString('id="gap-out-of-scope"', $this->page(route('gap.show', $goal)));
    }

    public function test_cv_import_prechecks_profile_skills_on_goal_picker(): void
    {
        $this->post(route('learners.store'), ['display_name' => 'Fictional Picker Learner'])
            ->assertRedirectToRoute('home');
        $learner = Learner::query()->where('display_name', 'Fictional Picker Learner')->sole();

        $this->post(route('profile.import.store'), ['sample' => 'django-api-builder'])
            ->assertRedirectToRoute('profile.draft');
        $draft = $this->xpath($this->page(route('profile.draft')));
        $rows = [];
        foreach ($draft->query('//input[starts-with(@name, "skills[") and contains(@name, "][name]")]') as $index => $input) {
            $this->assertInstanceOf(DOMElement::class, $input);
            $rows[$index] = ['name' => $input->getAttribute('value')];
        }
        $this->post(route('profile.draft.confirm'), [
            'draft_token' => (string) $draft->evaluate('string(//input[@name="draft_token"]/@value)'),
            'skills' => $rows,
        ])->assertRedirectToRoute('goals.create');

        $known = $learner->skills()->whereNotNull('skill_id')->pluck('skill_id')->map(fn (mixed $id): int => (int) $id)->all();
        $this->assertNotEmpty($known, 'The sample CV matches catalog skills.');

        $xpath = $this->xpath($this->page(route('goals.create')));
        $this->assertEqualsCanonicalizing($known, $this->checkedIds($xpath, 'known_skill_ids[]'));
        $this->assertSame([], $this->checkedIds($xpath, 'target_skill_ids[]'));

        $badged = $this->texts($xpath, '//tr[@data-from-profile]//strong');
        $this->assertEqualsCanonicalizing(Skill::query()->whereKey($known)->pluck('name')->all(), $badged);
        $this->assertCount(count($known), $xpath->query('//tr[@data-from-profile]/td[1][contains(., "From profile")]'));
    }

    public function test_unchecking_on_picker_never_mutates_profile(): void
    {
        $this->actingAsLearner('django-api-builder');
        $learner = $this->learner('django-api-builder');
        $laravel = $this->skill('Laravel');
        $this->post(route('profile.skills.store'), [
            'skill_id' => $laravel->id, 'intent' => SkillIntent::Target->value, 'level' => 'unknown',
        ])->assertRedirect(route('profile.show'));
        $saved = $this->profileRows($learner);
        $known = $learner->skills()->where('intent', SkillIntent::Known)->pluck('skill_id')->map(fn (mixed $id): int => (int) $id)->all();

        $xpath = $this->xpath($this->page(route('goals.create')));
        $this->assertEqualsCanonicalizing($known, $this->checkedIds($xpath, 'known_skill_ids[]'));
        $this->assertSame([$laravel->id], $this->checkedIds($xpath, 'target_skill_ids[]'));

        // A failed description keeps the profile defaults.
        $this->from(route('goals.create'))->post(route('goals.store-description'), ['description' => ''])
            ->assertSessionHasErrors('description');
        $xpath = $this->xpath($this->page(route('goals.create')));
        $this->assertEqualsCanonicalizing($known, $this->checkedIds($xpath, 'known_skill_ids[]'));
        $this->assertSame([$laravel->id], $this->checkedIds($xpath, 'target_skill_ids[]'));

        // A failed catalog submit restores each group as sent, a cleared one included.
        $this->from(route('goals.create'))->post(route('goals.store-skills'), [
            'goal_form' => 'catalog', 'known_skill_ids' => [$laravel->id],
        ])->assertSessionHasErrors('target_skill_ids');
        $xpath = $this->xpath($this->page(route('goals.create')));
        $this->assertSame([$laravel->id], $this->checkedIds($xpath, 'known_skill_ids[]'));
        $this->assertSame([], $this->checkedIds($xpath, 'target_skill_ids[]'));

        // Submit with every profile box unchecked.
        $docker = $this->skill('Docker');
        $this->post(route('goals.store-skills'), ['goal_form' => 'catalog', 'target_skill_ids' => [$docker->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $learner->goals()->count());
        $this->assertSame($saved, $this->profileRows($learner));

        $xpath = $this->xpath($this->page(route('goals.create')));
        $this->assertEqualsCanonicalizing($known, $this->checkedIds($xpath, 'known_skill_ids[]'));
        $this->assertSame([$laravel->id], $this->checkedIds($xpath, 'target_skill_ids[]'));
    }

    public function test_journey_bar_marks_current_stage(): void
    {
        $this->actingAsLearner('django-api-builder');
        $this->assertCurrentStage('1. Profile', route('profile.show'));
        $this->assertCurrentStage('2. Goal', route('goals.create'));

        $goal = $this->describeGoal(self::TASK_API);
        $this->assertCurrentStage('2. Goal', route('goals.outcome', $goal));
        $this->assertCurrentStage('3. Skill Gap', route('gap.show', $goal));

        $this->buildPath($goal);
        $this->assertCurrentStage('4. Learning Path', route('path.show', $goal));
        $this->assertCurrentStage('2. Goal', route('goals.edit', $goal));
        $this->assertCurrentStage('4. Learning Path', route('revision.preview', ['goal' => $goal, 'source' => 'retry']));
    }

    public function test_no_external_font_or_cdn_urls(): void
    {
        $pages = [$this->page(route('learners.index'))];
        $this->actingAsLearner('django-api-builder');
        foreach ([route('home'), route('profile.show'), route('profile.import')] as $url) {
            $pages[] = $this->page($url);
        }
        $this->post(route('profile.import.store'), ['sample' => 'api-consumer'])->assertRedirectToRoute('profile.draft');
        $pages[] = $this->page(route('profile.draft'));
        $pages[] = $this->page(route('goals.create'));

        $goal = $this->describeGoal(self::TASK_API);
        $pages[] = $this->page(route('goals.outcome', $goal));
        $pages[] = $this->page(route('gap.show', $goal));
        $this->buildPath($goal);
        $this->post(route('proposals.store'), ['name' => 'Fictional Framework', 'intent' => SkillIntent::Target->value])
            ->assertSessionHasNoErrors();
        foreach ([
            route('home'),
            route('path.show', $goal),
            route('goals.edit', $goal),
            route('revision.preview', ['goal' => $goal, 'source' => 'retry']),
            route('proposals.index'),
            route('review.index'),
        ] as $url) {
            $pages[] = $this->page($url);
        }

        foreach ($pages as $html) {
            foreach (['fonts.googleapis', 'cdn.', 'unpkg', 'jsdelivr'] as $needle) {
                $this->assertStringNotContainsString($needle, $html);
            }
            // Every stylesheet, script, image and style source comes from the app itself.
            $xpath = $this->xpath($html);
            foreach ($xpath->query('//link/@href | //script/@src | //img/@src | //source/@src | //iframe/@src') as $url) {
                $this->assertSameOrigin((string) $url->nodeValue);
            }
            foreach ($xpath->query('//style | //@style') as $style) {
                $this->assertStyleIsSelfContained((string) $style->textContent);
            }
        }

        $css = (string) file_get_contents(public_path('css/app.css'));
        $this->assertStyleIsSelfContained($css);
        foreach (['fonts.googleapis', 'cdn.', 'unpkg', 'jsdelivr'] as $needle) {
            $this->assertStringNotContainsString($needle, $css);
        }
    }

    /**
     * A relative URL resolves against the page, so only one that names a
     * scheme or a host can leave the app. A data: URL carries its own content.
     */
    private function assertSameOrigin(string $url): void
    {
        $url = trim($url);
        if (str_starts_with($url, 'data:') || preg_match('#^([a-z][a-z0-9+.-]*:|//)#i', $url) !== 1) {
            return;
        }

        $origin = fn (string $value): array => [
            parse_url($value, PHP_URL_SCHEME) ?? parse_url(url('/'), PHP_URL_SCHEME),
            parse_url($value, PHP_URL_HOST),
            parse_url($value, PHP_URL_PORT),
        ];
        $this->assertSame($origin(url('/')), $origin($url), "External URL: {$url}");
    }

    private function assertStyleIsSelfContained(string $css): void
    {
        $this->assertStringNotContainsString('@import', $css);
        preg_match_all('/url\(\s*["\']?([^"\')]*)/i', $css, $urls);
        foreach ($urls[1] as $url) {
            $this->assertSameOrigin($url);
        }
    }

    private function learner(string $slug): Learner
    {
        return Learner::query()->where('slug', $slug)->sole();
    }

    private function actingAsLearner(string $slug): void
    {
        $this->withSession([CurrentLearner::SESSION_KEY => $this->learner($slug)->id]);
    }

    private function skill(string $name): Skill
    {
        return Skill::query()->where('name', $name)->sole();
    }

    private function describeGoal(string $outcome): Goal
    {
        $this->post(route('goals.store-description'), ['description' => $outcome])->assertSessionHasNoErrors();

        return Goal::query()->latest('id')->firstOrFail();
    }

    private function buildPath(Goal $goal): LearningPath
    {
        $this->post(route('path.build', $goal))->assertRedirect(route('path.show', $goal));

        return $goal->paths()->sole();
    }

    private function applyRevision(Goal $goal, string $preview): TestResponse
    {
        $this->assertSame(1, preg_match('/name="preview" value="([^"]+)"/', $preview, $shown), 'The preview has an apply form.');

        return $this->post(route('revision.apply', $goal), ['preview' => $shown[1], 'source' => 'goal']);
    }

    private function plannedStep(GapItem $item, int $instructions): PlannedStep
    {
        return new PlannedStep(
            $item->capabilityKey,
            $item->skillLabel,
            "LLM title for {$item->capabilityKey}",
            "LLM mission for {$item->capabilityKey}.",
            'This is the next thing to learn for your outcome.',
            20,
            "LLM criterion for {$item->capabilityKey}.",
            $item->requirementId,
            false,
            array_map(fn (int $n): string => "LLM action {$n} for {$item->capabilityKey}.", range(1, $instructions)),
        );
    }

    /**
     * The rule of spec V2 §7, restated here so that a relaxed production rule
     * fails: 3 to 5 trimmed, nonblank, unnumbered strings.
     */
    private function assertGuidedSteps(LearningPath $path): void
    {
        $steps = $path->steps()->get();
        $this->assertNotEmpty($steps);
        foreach ($steps as $step) {
            $instructions = $step->instructions;
            $this->assertIsArray($instructions, $step->outcome_key);
            $this->assertGreaterThanOrEqual(3, count($instructions), $step->outcome_key);
            $this->assertLessThanOrEqual(5, count($instructions), $step->outcome_key);
            foreach ($instructions as $instruction) {
                $this->assertIsString($instruction);
                $this->assertNotSame('', $instruction, $step->outcome_key);
                $this->assertSame(trim($instruction), $instruction, $step->outcome_key);
                $this->assertDoesNotMatchRegularExpression('/^(\(?\d+[.):]|[-*+•‣◦▪–—·])/u', $instruction);
                $this->assertNotSame($step->exercise, $instruction);
                $this->assertNotSame($step->completion_criterion, $instruction);
            }
        }
    }

    /**
     * The next exercise and every upcoming step list their instructions in an
     * <ol>, apart from the mission and the criterion.
     */
    private function assertEveryStepIsRendered(Goal $goal, LearningPath $path): void
    {
        $xpath = $this->xpath($this->page(route('path.show', $goal)));
        $steps = $path->steps()->get();
        $this->assertGreaterThan(1, $steps->count(), 'There is an upcoming step to check.');
        $next = $steps->firstOrFail();
        $spotlight = '//*[@id="next-exercise"]';

        $this->assertSame($next->instructions, $this->texts($xpath, $spotlight.'//ol[@data-step-instructions]/li'));
        $this->assertSame($next->exercise, trim((string) $xpath->evaluate("string({$spotlight}//*[@data-step-mission])")));
        $this->assertStringContainsString(
            $next->completion_criterion,
            (string) $xpath->evaluate("string({$spotlight}//*[@data-step-criterion])"),
        );
        $this->assertCount(0, $xpath->query($spotlight.'//ol[@data-step-instructions]//*[@data-step-mission or @data-step-criterion]'));

        foreach ($steps->skip(1) as $step) {
            $this->assertSame(
                $step->instructions,
                $this->texts($xpath, '//*[@id="step-'.$step->id.'"]//ol/li'),
                $step->outcome_key,
            );
        }
    }

    private function assertProgressBar(DOMXPath $xpath, int $total, int $minutes): void
    {
        $bar = '//*[@role="progressbar"]';
        $this->assertCount(1, $xpath->query($bar));
        $this->assertSame('0', $xpath->evaluate("string({$bar}/@aria-valuenow)"));
        $this->assertSame((string) $total, $xpath->evaluate("string({$bar}/@aria-valuemax)"));
        $this->assertSame("0 of {$total} done, {$minutes} min left", $xpath->evaluate("string({$bar}/@aria-valuetext)"));
        $this->assertCount(1, $xpath->query($bar.'/div['.$this->hasClass('progress').']/div['.$this->hasClass('progress-bar').']'));
    }

    private function hasClass(string $class): string
    {
        return 'contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")';
    }

    private function assertCurrentStage(string $label, string $url): void
    {
        $xpath = $this->xpath($this->page($url));

        $this->assertSame(
            [$label],
            $this->texts($xpath, '//nav[contains(@class, "journey-bar")]//*[@aria-current="step"]'),
            "Current stage on {$url}",
        );
    }

    private function page(string $url): string
    {
        return (string) $this->get($url)->assertOk()->getContent();
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8">'.$html);

        return new DOMXPath($document);
    }

    /**
     * @return list<string>
     */
    private function texts(DOMXPath $xpath, string $query): array
    {
        $texts = [];
        foreach ($xpath->query($query) as $node) {
            $texts[] = trim($node->textContent);
        }

        return $texts;
    }

    /**
     * @return list<int>
     */
    private function checkedIds(DOMXPath $xpath, string $field): array
    {
        $ids = [];
        foreach ($xpath->query('//input[@name="'.$field.'" and @checked]/@value') as $value) {
            $ids[] = (int) $value->nodeValue;
        }

        return $ids;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function profileRows(Learner $learner): array
    {
        return $learner->skills()->orderBy('id')->get()
            ->map(fn (LearnerSkill $skill): array => $skill->getAttributes())
            ->all();
    }

    /**
     * @param  list<string>  $needles
     */
    private function assertInOrder(string $html, array $needles): void
    {
        $from = 0;
        foreach ($needles as $needle) {
            $at = strpos($html, $needle, $from);
            $this->assertNotFalse($at, "Missing, or out of order: {$needle}");
            $from = $at + strlen($needle);
        }
    }
}
