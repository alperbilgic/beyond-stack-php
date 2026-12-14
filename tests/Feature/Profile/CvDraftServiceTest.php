<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Data\CvDraftSkill;
use App\Data\CvExtractionResult;
use App\Enums\LlmFailureReason;
use App\Enums\SkillLevel;
use App\Models\Skill;
use App\Services\Profile\CvDraftService;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class CvDraftServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_deterministic_extraction_matches_catalog_and_levels(): void
    {
        config(['llm.enabled' => false]);
        $experience = 'Built REST APIs with Django and SQL for four years.';

        $result = app(CvDraftService::class)->extract($experience.' Mentioned Docker once.');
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

        $this->assertEquals($expected, app(CvDraftService::class)->extract('Mentored the team on Django.'));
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
        $text = $longSentence.' Built a tracker. Led a review. Developed a tool. Designed a form. Implemented an endpoint.';

        $result = app(CvDraftService::class)->extract($text);

        $this->assertSame([
            'Maintained '.str_repeat('é', 189),
            'Built a tracker.',
            'Led a review.',
            'Developed a tool.',
            'Designed a form.',
        ], $result->experienceNotes);
    }
}
