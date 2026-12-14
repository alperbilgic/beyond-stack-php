<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Data\CvDraftSkill;
use App\Data\CvExtractionResult;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Http\Requests\ImportCvRequest;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\Skill;
use App\Support\CurrentLearner;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class CvImportFlowTest extends TestCase
{
    use RefreshDatabase;

    private const CV = 'Built REST APIs with Django and SQL for four years.';

    /** Long enough around the skills that their sentence may be kept as evidence. */
    private const QUOTABLE = self::CV.' Outside work the applicant enjoys long walks, reads widely about history, cooks for friends on weekends and volunteers at a local library.';

    private Learner $learner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SkillCatalogSeeder::class);
        $this->learner = Learner::factory()->create(['experience_summary' => null]);
        $this->select($this->learner);
    }

    public function test_import_page_offers_upload_paste_and_sample(): void
    {
        $this->get(route('profile.import'))
            ->assertOk()
            ->assertSee('name="cv_file"', false)
            ->assertSee('name="cv_text"', false)
            ->assertSee('name="sample"', false)
            ->assertDontSee("We couldn't read any skills", false);
    }

    public function test_import_page_offers_three_sources_with_labels(): void
    {
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8">'.$this->get(route('profile.import'))->assertOk()->getContent());
        $xpath = new \DOMXPath($document);

        foreach (['cv_file', 'cv_text', 'sample'] as $field) {
            $controls = $xpath->query("//*[@name='{$field}']");
            $this->assertNotFalse($controls);
            $this->assertGreaterThan(0, $controls->length, $field);

            foreach ($controls as $control) {
                $this->assertInstanceOf(\DOMElement::class, $control);
                $labels = $xpath->query("//label[@for='{$control->getAttribute('id')}'] | ancestor::label", $control);
                $this->assertNotFalse($labels);
                $this->assertSame(1, $labels->length, "{$field} has one label");
                $label = $labels->item(0);
                $this->assertInstanceOf(\DOMElement::class, $label);
                $this->assertNotSame('', trim($label->textContent), "{$field} label has text");
                $this->assertStringNotContainsString('sr-only', $label->getAttribute('class'));
            }
        }
    }

    public function test_each_sample_is_imported_by_its_own_labelled_button(): void
    {
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8">'.$this->get(route('profile.import'))->assertOk()->getContent());
        $xpath = new \DOMXPath($document);
        $form = '//form[@method="POST" and @action="'.route('profile.import.store').'"]';

        $this->assertSame((float) count(ImportCvRequest::SAMPLES), $xpath->evaluate('count(//*[@name="sample"])'));

        foreach (ImportCvRequest::SAMPLES as $slug => $name) {
            $button = $form.'//button[@type="submit" and @name="sample" and @value="'.$slug.'"]';
            $this->assertSame(1.0, $xpath->evaluate("count({$button})"), $slug);
            $this->assertSame($name, trim((string) $xpath->evaluate("string({$button})")));

            // The label replaces the accessible name, so it has to contain the button's text.
            $label = '//label[@for="'.$xpath->evaluate("string({$button}/@id)").'"]';
            $this->assertSame(1.0, $xpath->evaluate("count({$label})"), $slug);
            $this->assertStringContainsString($name, (string) $xpath->evaluate("string({$label})"));

            // What activating that one button sends is enough on its own.
            $this->post(route('profile.import.store'), ['sample' => $slug])
                ->assertRedirect(route('profile.draft'))
                ->assertSessionHasNoErrors();
        }
    }

    public function test_paste_text_shows_editable_draft(): void
    {
        $this->post(route('profile.import.store'), ['cv_text' => self::QUOTABLE])
            ->assertRedirect(route('profile.draft'));

        $response = $this->get(route('profile.draft'))->assertOk();

        $response->assertSee('value="Django"', false)
            ->assertSee('value="REST API"', false)
            ->assertSee('value="SQL"', false)
            ->assertSee('Skills were matched without the AI assistant.')
            ->assertSee('Evidence: Built REST APIs with Django and SQL for four years.')
            ->assertSee('name="experience_summary"', false)
            ->assertSee('Remove')
            ->assertSee('Add a skill')
            ->assertSee('Continue to goals')
            ->assertSee('Save corrections')
            ->assertDontSee('not in catalog');
        $this->assertSame(
            ['Django' => 'work_independently', 'REST API' => 'work_independently', 'SQL' => 'work_independently'],
            collect($this->draftForm()['skills'])->pluck('level', 'name')->sortKeys()->all(),
        );
    }

    public function test_pdf_upload_shows_draft(): void
    {
        $this->post(route('profile.import.store'), ['cv_file' => $this->fixture('cv-text.pdf')])
            ->assertRedirect(route('profile.draft'));

        $this->get(route('profile.draft'))->assertOk()->assertSee('value="Django"', false);
    }

    public function test_sample_cv_loads(): void
    {
        $this->post(route('profile.import.store'), ['sample' => 'django-api-builder'])
            ->assertRedirect(route('profile.draft'));

        $this->get(route('profile.draft'))
            ->assertOk()
            ->assertSee('value="Django"', false)
            ->assertSee('value="Python"', false);
    }

    public function test_llm_draft_shows_no_fallback_notice_and_marks_unlisted_skills(): void
    {
        $django = $this->skill('Django');
        FakeLlmClient::bind()->willExtract(new CvExtractionResult([
            new CvDraftSkill($django->id, 'Django framework', SkillLevel::GuideOthers, null),
            new CvDraftSkill(null, 'Underwater Basketry', SkillLevel::Unknown, null, SkillIntent::Target),
        ], [], false, null));

        $this->post(route('profile.import.store'), ['cv_text' => self::CV]);

        $this->get(route('profile.draft'))
            ->assertOk()
            ->assertDontSee('Skills were matched without the AI assistant.')
            // A catalog match is shown under its catalog name, which is what gets saved.
            ->assertSee('value="Django"', false)
            ->assertDontSee('value="Django framework"', false)
            ->assertSee('value="Underwater Basketry"', false)
            ->assertSee('not in catalog')
            ->assertSee('I want to learn this');
    }

    public function test_correct_remove_add_then_continue(): void
    {
        $this->post(route('profile.import.store'), ['cv_text' => self::QUOTABLE]);
        $form = $this->draftForm();
        $form['skills'] = $this->edit($form['skills'], 'Django', ['name' => 'flask']);
        $form['skills'] = $this->edit($form['skills'], 'SQL', ['remove' => '1']);
        $form['new_skill'] = ['name' => 'PHP', 'level' => 'unknown'];

        $this->post(route('profile.draft.confirm'), $form)
            ->assertRedirect(Route::has('goals.create') ? route('goals.create') : route('profile.show'));

        $this->assertEqualsCanonicalizing(['Flask', 'REST API', 'PHP'], $this->savedLevels()->keys()->all());
        $this->assertSame(SkillLevel::Unknown, $this->savedLevels()['PHP']);
        // Flask is a different skill: Django's suggestion and evidence are not carried over.
        $flask = $this->learner->skills()->where('skill_id', $this->skill('Flask')->id)->sole();
        $this->assertSame(SkillLevel::Unknown, $flask->level);
        $this->assertNull($flask->evidence_note);
        // The untouched match keeps the sentence the replaced one lost.
        $rest = $this->learner->skills()->where('skill_id', $this->skill('REST API')->id)->sole();
        $this->assertSame(self::CV, $rest->evidence_note);
        $this->assertSame(SkillLevel::WorkIndependently, $this->savedLevels()['REST API']);
        $this->assertNull(session('cv_draft'));
        $this->get(route('profile.draft'))->assertRedirect(route('profile.import'));
    }

    public function test_a_replaced_match_saves_the_level_the_learner_chose(): void
    {
        $this->post(route('profile.import.store'), ['cv_text' => self::QUOTABLE]);
        $form = $this->draftForm();
        $form['skills'] = $this->edit($form['skills'], 'Django', ['name' => 'Flask', 'level' => 'follow_example']);

        $this->post(route('profile.draft.confirm'), $form)->assertRedirect();

        $flask = $this->learner->skills()->where('skill_id', $this->skill('Flask')->id)->sole();
        $this->assertSame(SkillLevel::FollowExample, $flask->level);
        $this->assertNull($flask->evidence_note);
    }

    public function test_saving_a_replaced_match_unrates_it_and_it_can_then_be_rated(): void
    {
        $this->post(route('profile.import.store'), ['cv_text' => self::CV]);
        $form = $this->draftForm();
        $form['skills'] = $this->edit($form['skills'], 'Django', ['name' => 'Flask']);
        $this->put(route('profile.draft.update'), $form);

        $saved = $this->draftForm();
        $this->assertSame('unknown', collect($saved['skills'])->pluck('level', 'name')['Flask']);
        $saved['skills'] = $this->edit($saved['skills'], 'Flask', ['level' => 'work_independently']);
        $this->post(route('profile.draft.confirm'), $saved);

        $this->assertSame(SkillLevel::WorkIndependently, $this->savedLevels()['Flask']);
    }

    public function test_the_pasted_cv_is_not_retained_after_confirm(): void
    {
        $inputs = [
            'one sentence' => ['Built SENTINELTOOL services with Django and SQL for four years.'],
            'short lines' => ['Built Django', 'Used SQL'],
            'several sentences' => [
                'Built REST APIs with Django for a tracker.',
                'Designed SQL queries for the reporting screens.',
                'Maintained Docker images for the whole team.',
            ],
        ];

        foreach ($inputs as $case => $lines) {
            $this->post(route('profile.import.store'), ['cv_text' => implode("\n", $lines)]);
            $this->post(route('profile.draft.confirm'), $this->draftForm())->assertRedirect();

            $kept = $this->learner->refresh()->experience_summary."\n"
                .$this->learner->skills()->pluck('evidence_note')->implode("\n");
            $copied = array_filter($lines, static fn (string $line): bool => str_contains($kept, rtrim($line, '.')));
            $this->assertLessThan(count($lines), count($copied), $case);
            $this->assertNotSame(0, $this->learner->skills()->count(), $case);
            $session = serialize(session()->all());
            foreach ($lines as $line) {
                $this->assertStringNotContainsString($line, $session, $case);
            }
            $this->learner->skills()->delete();
            $this->learner->update(['experience_summary' => null]);
        }
    }

    public function test_a_short_cv_keeps_no_excerpt(): void
    {
        $this->post(route('profile.import.store'), ['cv_text' => self::CV]);

        $this->get(route('profile.draft'))
            ->assertSee('No excerpt from the CV is kept for this skill.')
            ->assertDontSee('Evidence:');
    }

    public function test_a_cv_echoed_as_a_skill_name_is_not_retained(): void
    {
        $cv = 'SENTINEL engineer who built the billing service with Django for a fictional club.';
        FakeLlmClient::bind()->willExtract(new CvExtractionResult([
            new CvDraftSkill($this->skill('Django')->id, $cv, SkillLevel::WorkIndependently, null),
            new CvDraftSkill(null, $cv, SkillLevel::Unknown, null),
        ], [], false, null));

        $this->post(route('profile.import.store'), ['cv_text' => $cv]);
        $this->assertStringNotContainsString('SENTINEL', serialize(session()->all()));
        $this->post(route('profile.draft.confirm'), $this->draftForm())->assertRedirect();

        $this->assertSame(['Django'], $this->savedLevels()->keys()->all());
        $this->assertStringNotContainsString('SENTINEL', (string) json_encode([
            $this->learner->skills()->get()->toArray(),
            $this->learner->refresh()->toArray(),
        ]));
    }

    public function test_an_invalid_current_form_returns_the_review_page_and_keeps_the_draft(): void
    {
        $this->post(route('profile.import.store'), ['cv_text' => self::QUOTABLE]);
        $form = $this->draftForm();
        $stored = session('cv_draft');
        $bad = ['draft_token' => $form['draft_token']];
        $cases = [
            'skill name' => ['skills' => [['name' => ['x'], 'level' => 'unknown']]],
            'level' => ['skills' => [['name' => 'Django', 'level' => ['x']]]],
            'remove' => ['skills' => [['name' => 'Django', 'remove' => ['x']]]],
            'skills' => ['skills' => 'x'],
            'new skill name' => ['new_skill' => ['name' => ['x']]],
            'new skill level' => ['new_skill' => ['name' => 'PHP', 'level' => ['x']]],
            'experience notes' => ['experience_summary' => ['x']],
        ];

        foreach (['profile.draft.update' => 'put', 'profile.draft.confirm' => 'post'] as $route => $method) {
            foreach ($cases as $case => $input) {
                $this->{$method}(route($route), $bad + $input)
                    ->assertRedirect(route('profile.draft'));

                // The page's error list is the check: asserting on the session here would consume the flash.
                $response = $this->get(route('profile.draft'));
                $this->assertSame(200, $response->getStatusCode(), "{$route}: {$case}");
                $response->assertSee('Please fix the following');
                $this->assertSame($form['draft_token'], $this->readForm($response)['draft_token'], "{$route}: {$case}");
                $this->assertSame($stored, session('cv_draft'), "{$route}: {$case}");
            }
        }
        $this->assertSame(0, LearnerSkill::query()->count());
    }

    public function test_an_invalid_stale_form_flashes_nothing(): void
    {
        $this->post(route('profile.import.store'), ['cv_text' => self::CV]);
        $stale = $this->draftForm();
        $stale['experience_summary'] = 'PRIVATE NOTES OF THE FIRST LEARNER';
        $stale['skills'][0]['level'] = 'bogus';
        $other = Learner::factory()->create();
        $this->select($other);

        // The other learner has no draft yet.
        $this->put(route('profile.draft.update'), $stale)->assertRedirect(route('profile.import'));
        $this->assertNull(session('_old_input'));

        // The other learner has a newer draft of their own.
        $this->post(route('profile.import.store'), ['cv_text' => 'Built Docker images.']);
        foreach (['profile.draft.update' => 'put', 'profile.draft.confirm' => 'post'] as $route => $method) {
            $this->{$method}(route($route), $stale)->assertRedirect(route('profile.draft'))->assertSessionHasNoErrors();
            $this->assertNull(session('_old_input'), $route);
        }
        $this->get(route('profile.draft'))->assertDontSee('PRIVATE NOTES OF THE FIRST LEARNER');
    }

    public function test_old_input_is_reused_only_for_the_same_draft_version(): void
    {
        $this->post(route('profile.import.store'), ['cv_text' => self::CV]);
        $form = $this->draftForm();
        $form['experience_summary'] = 'Typed before the error.';
        $form['skills'][0]['level'] = 'bogus';

        $this->put(route('profile.draft.update'), $form)->assertRedirect(route('profile.draft'));
        $this->get(route('profile.draft'))->assertSee('Typed before the error.');

        $this->withSession(['_old_input' => ['draft_token' => 'another-version', 'experience_summary' => 'LEAKED NOTES']])
            ->get(route('profile.draft'))
            ->assertDontSee('LEAKED NOTES');
    }

    public function test_an_upload_php_rejected_as_too_large_shows_recovery(): void
    {
        $rejected = new UploadedFile(base_path('tests/Fixtures/cv-text.pdf'), 'cv.pdf', 'application/pdf', UPLOAD_ERR_INI_SIZE, true);

        $this->followingRedirects()->post(route('profile.import.store'), ['cv_file' => $rejected])
            ->assertOk()
            ->assertSee('Enter skills manually')
            ->assertSee('Use a PDF of 5 MB or less.');
    }

    public function test_continue_redirects_to_goals_when_that_route_exists(): void
    {
        if (! Route::has('goals.create')) {
            Route::get('/goals/new', static fn (): string => '')->name('goals.create');
            Route::getRoutes()->refreshNameLookups();
        }
        $this->post(route('profile.import.store'), ['cv_text' => self::CV]);

        $this->post(route('profile.draft.confirm'), $this->draftForm())
            ->assertRedirect(route('goals.create'));
    }

    public function test_save_corrections_keeps_the_edits_in_the_draft_only(): void
    {
        $this->post(route('profile.import.store'), ['cv_text' => self::CV]);
        $form = $this->draftForm();
        $form['skills'] = $this->edit($form['skills'], 'SQL', ['remove' => '1']);
        $form['new_skill'] = ['name' => 'React', 'level' => 'follow_example'];
        $form['experience_summary'] = '';

        $this->put(route('profile.draft.update'), $form)->assertRedirect(route('profile.draft'));

        $saved = $this->draftForm();
        $this->assertEqualsCanonicalizing(['Django', 'REST API', 'React.js'], array_column($saved['skills'], 'name'));
        $this->assertSame('', $saved['experience_summary']);
        $this->assertSame(0, LearnerSkill::query()->count());
    }

    public function test_continue_without_rating_keeps_unknown(): void
    {
        $this->post(route('profile.import.store'), ['cv_text' => 'Mentioned Docker and SQL once.']);

        $this->post(route('profile.draft.confirm'), $this->draftForm())->assertRedirect();

        $this->assertSame(
            ['Docker' => SkillLevel::Unknown, 'SQL' => SkillLevel::Unknown],
            $this->savedLevels()->sortKeys()->all(),
        );
    }

    public function test_levels_that_were_not_submitted_are_saved_as_unknown(): void
    {
        $this->learner->update(['experience_summary' => 'Earlier summary.']);
        $this->post(route('profile.import.store'), ['cv_text' => 'Used Docker once.']);

        $this->post(route('profile.draft.confirm'), ['draft_token' => $this->draftForm()['draft_token']])
            ->assertRedirect();

        $this->assertSame(['Docker' => SkillLevel::Unknown], $this->savedLevels()->all());
        // No build sentence, so the learner's own summary is kept.
        $this->assertSame('Earlier summary.', $this->learner->refresh()->experience_summary);
    }

    public function test_draft_is_invisible_to_another_learner(): void
    {
        $this->post(route('profile.import.store'), ['cv_text' => self::CV]);
        $form = $this->draftForm();
        $other = Learner::factory()->create();
        $this->select($other);

        $this->get(route('profile.draft'))->assertRedirect(route('profile.import'));
        $this->put(route('profile.draft.update'), $form)->assertRedirect(route('profile.import'));
        $this->post(route('profile.draft.confirm'), $form)->assertRedirect(route('profile.import'));
        $this->assertSame(0, LearnerSkill::query()->count());

        $this->select($this->learner);
        $this->get(route('profile.draft'))->assertOk()->assertSee('value="Django"', false);
    }

    public function test_a_stale_form_does_not_change_a_newer_draft(): void
    {
        $this->post(route('profile.import.store'), ['cv_text' => self::CV]);
        $stale = $this->draftForm();
        $this->post(route('profile.import.store'), ['cv_text' => 'Built Docker images.']);

        $this->post(route('profile.draft.confirm'), $stale)->assertRedirect(route('profile.draft'));

        $this->assertSame(0, LearnerSkill::query()->count());
        $this->assertSame(['Docker'], array_column($this->draftForm()['skills'], 'name'));
    }

    public function test_bad_inputs_show_recovery(): void
    {
        Storage::fake('local');
        $inputs = [
            'empty PDF upload' => ['cv_file' => UploadedFile::fake()->createWithContent('cv.pdf', '')],
            'non-PDF upload' => ['cv_file' => UploadedFile::fake()->create('cv.txt', 4, 'text/plain')],
            'text renamed to pdf' => ['cv_file' => UploadedFile::fake()->createWithContent('cv.pdf', self::CV)],
            'empty paste' => ['cv_text' => '   '],
            '6 MB PDF' => ['cv_file' => UploadedFile::fake()->create('cv.pdf', 6144, 'application/pdf')],
            'image-only PDF' => ['cv_file' => $this->fixture('cv-image-only.pdf')],
            'no catalog match' => ['cv_text' => 'Gardening and poetry.'],
            'unknown sample' => ['sample' => '../../.env'],
        ];

        foreach ($inputs as $case => $input) {
            $response = $this->followingRedirects()->post(route('profile.import.store'), $input);

            $response->assertOk();
            foreach (["We couldn't read any skills", 'Try again', 'Enter skills manually'] as $text) {
                $this->assertStringContainsString($text, html_entity_decode((string) $response->getContent(), ENT_QUOTES), $case);
            }
            $this->assertNull(session('cv_draft'), $case);
            // The pasted CV must not survive in the session as old input.
            $this->assertNull(session('_old_input'), $case);
        }

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, LearnerSkill::query()->count());
    }

    public function test_rejected_paste_is_not_flashed_to_the_session(): void
    {
        $this->post(route('profile.import.store'), ['cv_text' => str_repeat('SENTINEL-RAW-CV ', 5000)])
            ->assertRedirect(route('profile.import'));

        $this->assertNull(session('_old_input'));
        $this->assertStringNotContainsString('SENTINEL-RAW-CV', serialize(session()->all()));
    }

    public function test_profile_routes_need_a_selected_learner(): void
    {
        $this->flushSession();

        $this->get(route('profile.import'))->assertRedirect(route('learners.index'));
        $this->get(route('profile.draft'))->assertRedirect(route('learners.index'));
        $this->get(route('profile.show'))->assertRedirect(route('learners.index'));
    }

    private function select(Learner $learner): void
    {
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id]);
    }

    private function skill(string $name): Skill
    {
        return Skill::query()->where('name', $name)->firstOrFail();
    }

    private function fixture(string $name): UploadedFile
    {
        return new UploadedFile(base_path('tests/Fixtures/'.$name), $name, 'application/pdf', null, true);
    }

    /**
     * The fields a browser would submit from the rendered draft page.
     *
     * @return array{draft_token: string, skills: list<array<string, string>>, experience_summary: string}
     */
    private function draftForm(): array
    {
        $response = $this->get(route('profile.draft'));
        $response->assertOk();

        return $this->readForm($response);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array{draft_token: string, skills: list<array<string, string>>, experience_summary: string}
     */
    private function readForm(TestResponse $response): array
    {
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8">'.$response->getContent());
        $xpath = new \DOMXPath($document);
        $value = static fn (string $query): string => (string) $xpath->evaluate("string({$query})");

        $skills = [];
        for ($i = 0; $xpath->query("//input[@name='skills[{$i}][name]']")->length > 0; $i++) {
            $skills[] = [
                'name' => $value("//input[@name='skills[{$i}][name]']/@value"),
                'level' => $value("//select[@name='skills[{$i}][level]']/option[@selected]/@value"),
            ];
        }

        return [
            'draft_token' => $value("//input[@name='draft_token']/@value"),
            'skills' => $skills,
            'experience_summary' => trim($value("//textarea[@name='experience_summary']")),
        ];
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @param  array<string, string>  $changes
     * @return list<array<string, string>>
     */
    private function edit(array $rows, string $name, array $changes): array
    {
        $index = array_search($name, array_column($rows, 'name'), true);
        $this->assertIsInt($index);
        $rows[$index] = $changes + $rows[$index];

        return $rows;
    }

    /** @return Collection<string, SkillLevel> */
    private function savedLevels(): Collection
    {
        return $this->learner->skills()->with('skill')->get()
            ->mapWithKeys(static fn (LearnerSkill $skill): array => [$skill->label() => $skill->level]);
    }
}
