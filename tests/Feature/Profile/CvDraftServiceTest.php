<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Data\CvDraftSkill;
use App\Data\CvExtractionResult;
use App\Enums\LlmFailureReason;
use App\Enums\SkillLevel;
use App\Models\Learner;
use App\Models\Skill;
use App\Services\Profile\CvDraftService;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class CvDraftServiceTest extends TestCase
{
    use RefreshDatabase;

    private const FILLER = 'Outside work the applicant enjoys long walks, reads widely about history, cooks for friends on weekends, volunteers at a local library and is slowly learning to play the cello.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_deterministic_extraction_matches_catalog_and_levels(): void
    {
        config(['llm.enabled' => false]);
        $experience = 'Built REST APIs with Django and SQL for four years.';

        $result = app(CvDraftService::class)->extract($experience.' Mentioned Docker once. '.self::FILLER);
        $skills = collect($result->skills)->keyBy('name');

        $this->assertEqualsCanonicalizing(['REST API', 'Django', 'SQL', 'Docker'], $skills->keys()->all());
        foreach (['REST API', 'Django', 'SQL'] as $name) {
            $this->assertSame(SkillLevel::WorkIndependently, $skills[$name]->suggestedLevel);
            $this->assertStringContainsString('Built', $skills[$name]->evidence);
        }
        $this->assertSame(SkillLevel::Unknown, $skills['Docker']->suggestedLevel);
        $this->assertSame([$experience], $result->experienceNotes);
        $this->assertTrue($result->usedFallback);
        $this->assertSame(LlmFailureReason::Disabled, $result->fallbackReason);
    }

    public function test_llm_extraction_used_when_available(): void
    {
        $django = Skill::query()->where('name', 'Django')->firstOrFail();
        $expected = new CvExtractionResult(
            [new CvDraftSkill($django->id, 'Django', SkillLevel::GuideOthers, 'Mentored the team on Django.')],
            ['Mentored the team on Django.'],
            false,
            null,
        );
        FakeLlmClient::bind()->willExtract($expected);

        $this->assertEquals($expected, app(CvDraftService::class)->extract('Mentored the team on Django. '.self::FILLER));
    }

    public function test_llm_failure_falls_back_to_matcher(): void
    {
        FakeLlmClient::bind()->failWith(LlmFailureReason::Transport);

        $result = app(CvDraftService::class)->extract('Consumed REST APIs. Used Django. Implemented a Django endpoint.');
        $skills = collect($result->skills)->keyBy('name');

        $this->assertTrue($result->usedFallback);
        $this->assertSame(LlmFailureReason::Transport, $result->fallbackReason);
        $this->assertCount(2, $result->skills);
        $this->assertSame(SkillLevel::FollowExample, $skills['REST API']->suggestedLevel);
        $this->assertSame(SkillLevel::WorkIndependently, $skills['Django']->suggestedLevel);
        $this->assertSame('Implemented a Django endpoint.', $skills['Django']->evidence);
    }

    public function test_no_match_yields_empty_skills(): void
    {
        FakeLlmClient::bind();

        $this->assertSame([], app(CvDraftService::class)->extract('Gardening and poetry')->skills);
    }

    public function test_fallback_keeps_aliases_within_lines(): void
    {
        FakeLlmClient::bind();

        $result = app(CvDraftService::class)->extract("Worked with React\nJS and Vue.js");

        $this->assertSame(['React.js', 'JavaScript', 'Vue.js'], array_column($result->skills, 'name'));
    }

    public function test_invalid_utf8_does_not_create_spurious_aliases(): void
    {
        FakeLlmClient::bind();

        $result = app(CvDraftService::class)->extract("pr\xEAts and Docker");

        $this->assertSame(['Docker'], array_column($result->skills, 'name'));
    }

    public function test_fallback_limits_experience_notes_by_count_and_characters(): void
    {
        FakeLlmClient::bind();
        $longSentence = 'Maintained '.str_repeat('é', 200).'.';
        $text = $longSentence.' Built a tracker. Led a review. Developed a tool. Designed a form. Implemented an endpoint. '.self::FILLER;

        $result = app(CvDraftService::class)->extract($text);

        $this->assertSame([
            'Maintained '.str_repeat('é', 189),
            'Built a tracker.',
            'Led a review.',
            'Developed a tool.',
            'Designed a form.',
        ], $result->experienceNotes);
    }

    public function test_quoted_excerpts_never_cover_more_than_half_of_the_cv(): void
    {
        FakeLlmClient::bind();

        $result = app(CvDraftService::class)->extract("Built APIs with Django.\nUsed SQL daily.");
        $skills = collect($result->skills)->keyBy('name');

        $this->assertNull($skills['Django']->evidence);
        $this->assertSame('Used SQL daily.', $skills['SQL']->evidence);
        $this->assertSame([], $result->experienceNotes);
    }

    public function test_an_llm_echo_of_the_cv_is_not_kept(): void
    {
        $django = Skill::query()->where('name', 'Django')->firstOrFail();
        $cv = 'Built a task tracker with Django for a fictional club.';
        FakeLlmClient::bind()->willExtract(new CvExtractionResult(
            [new CvDraftSkill($django->id, 'Django', SkillLevel::FollowExample, 'CV text: '.$cv)],
            [$cv, 'Has shipped one web application.'],
            false,
            null,
        ));

        $result = app(CvDraftService::class)->extract($cv);

        $this->assertNull($result->skills[0]->evidence);
        $this->assertSame(['Has shipped one web application.'], $result->experienceNotes);
    }

    public function test_a_dropped_excerpt_never_becomes_a_building_claim(): void
    {
        $django = Skill::query()->where('name', 'Django')->firstOrFail();
        $cv = 'Mentored a team that reviews Django code.';
        FakeLlmClient::bind()->willExtract(new CvExtractionResult(
            [new CvDraftSkill($django->id, 'Django', SkillLevel::GuideOthers, $cv)],
            [$cv],
            false,
            null,
        ));

        $result = app(CvDraftService::class)->extract($cv);

        $this->assertNull($result->skills[0]->evidence);
        $this->assertSame(SkillLevel::GuideOthers, $result->skills[0]->suggestedLevel);
        $this->assertSame([], $result->experienceNotes);
    }

    public function test_imported_skill_names_are_catalog_names_or_short_labels(): void
    {
        $django = Skill::query()->where('name', 'Django')->firstOrFail();
        $echo = 'Spent four years on billing software for a fictional club.';
        FakeLlmClient::bind()->willExtract(new CvExtractionResult(
            [
                new CvDraftSkill($django->id, $echo, SkillLevel::Unknown, null),
                new CvDraftSkill(null, 'flask', SkillLevel::Unknown, null),
                new CvDraftSkill(null, $echo, SkillLevel::Unknown, null),
                new CvDraftSkill(null, str_repeat('x', 61), SkillLevel::Unknown, null),
                new CvDraftSkill(null, 'Ledger tooling', SkillLevel::Unknown, null),
            ],
            [],
            false,
            null,
        ));

        $result = app(CvDraftService::class)->extract($echo.' '.self::FILLER);

        $this->assertSame(['Django', 'Flask', 'Ledger tooling'], array_column($result->skills, 'name'));
        $this->assertNotNull($result->skills[1]->skillId);
    }

    public function test_short_labels_cannot_reassemble_the_cv(): void
    {
        FakeLlmClient::bind()->willExtract(new CvExtractionResult(
            [
                new CvDraftSkill(null, 'Ledger tooling upkeep', SkillLevel::Unknown, null),
                new CvDraftSkill(null, 'for fictional clubs', SkillLevel::Unknown, null),
            ],
            [],
            false,
            null,
        ));

        $result = app(CvDraftService::class)->extract('Ledger tooling upkeep for fictional clubs');

        $this->assertSame(['Ledger tooling upkeep'], array_column($result->skills, 'name'));
    }

    public function test_a_stored_draft_belongs_to_one_learner(): void
    {
        [$owner, $other] = Learner::factory()->count(2)->create()->all();
        $draft = new CvExtractionResult([], ['Built a tracker.'], true, LlmFailureReason::Disabled);
        $drafts = app(CvDraftService::class);

        $drafts->storeFor($owner, $draft);
        $token = $drafts->token();

        $this->assertEquals($draft, $drafts->currentFor($owner));
        $this->assertNull($drafts->currentFor($other));
        $this->assertTrue($drafts->isCurrentVersion($token));

        $drafts->storeFor($owner, $draft);
        $this->assertFalse($drafts->isCurrentVersion($token));

        $drafts->discard();
        $this->assertNull($drafts->currentFor($owner));
        $this->assertFalse($drafts->isCurrentVersion(''));
    }
}
