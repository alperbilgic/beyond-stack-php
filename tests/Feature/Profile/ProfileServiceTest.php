<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Data\CvDraftSkill;
use App\Data\CvExtractionResult;
use App\Data\LearnerContext;
use App\Data\LearnerSkillSnapshot;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Learner;
use App\Models\Skill;
use App\Services\Profile\CvDraftService;
use App\Services\Profile\ProfileService;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class ProfileServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_confirm_draft_persists_skills_and_discards_session(): void
    {
        FakeLlmClient::bind();
        $learner = Learner::factory()->create();
        $django = Skill::query()->where('name', 'Django')->firstOrFail();
        $sentinel = 'SENTINEL-RAW-CV';

        $drafts = app(CvDraftService::class);
        $draft = $drafts->extract("Technologies: Django.\n".$sentinel);
        $drafts->store($draft);

        $this->assertSame($draft->toArray(), session('cv_draft'));
        $this->assertStringNotContainsString($sentinel, json_encode(session('cv_draft'), JSON_THROW_ON_ERROR));
        $this->assertEquals($draft, $drafts->current());

        $summary = 'Maintained a fictional task tracker.';
        app(ProfileService::class)->confirmDraft($learner, $draft, $summary);

        $skill = $learner->skills()->sole();
        $this->assertSame($django->id, $skill->skill_id);
        $this->assertSame(SkillLevel::Unknown, $skill->level);
        $this->assertSame(SkillIntent::Known, $skill->intent);
        $this->assertSame($summary, $learner->fresh()->experience_summary);
        $this->assertNull(session('cv_draft'));
        $this->assertNull($drafts->current());

        foreach (Schema::getTables() as $table) {
            $rows = DB::table($table['name'])->get()->all();
            $this->assertStringNotContainsString($sentinel, json_encode($rows, JSON_THROW_ON_ERROR), $table['name']);
        }
    }

    public function test_confirm_draft_rolls_back_changes_and_keeps_draft_when_a_skill_cannot_be_saved(): void
    {
        $learner = Learner::factory()->create(['experience_summary' => 'Original summary.']);
        $django = Skill::query()->where('name', 'Django')->firstOrFail();
        $draft = new CvExtractionResult([
            new CvDraftSkill($django->id, 'Django', SkillLevel::Unknown, null),
            new CvDraftSkill(999999, 'Unavailable skill', SkillLevel::Unknown, null),
        ], [], false, null);
        $drafts = app(CvDraftService::class);
        $drafts->store($draft);

        try {
            app(ProfileService::class)->confirmDraft($learner, $draft, 'Uncommitted summary.');
            $this->fail('A draft referencing a missing catalog skill was accepted.');
        } catch (QueryException) {
            $this->assertSame('Original summary.', $learner->fresh()->experience_summary);
            $this->assertSame(0, $learner->skills()->count());
            $this->assertEquals($draft, $drafts->current());
        }
    }

    public function test_set_and_remove_skill(): void
    {
        $learner = Learner::factory()->create();
        $skill = Skill::query()->where('name', 'Django')->firstOrFail();
        $profiles = app(ProfileService::class);

        $known = $profiles->setSkill($learner, $skill, SkillIntent::Known, SkillLevel::Unknown, null);
        $updated = $profiles->setSkill($learner, $skill, SkillIntent::Known, SkillLevel::WorkIndependently, 'Built a tracker.');
        $target = $profiles->setSkill($learner, $skill, SkillIntent::Target, SkillLevel::Unknown, null);

        $this->assertSame($known->id, $updated->id);
        $this->assertSame(SkillLevel::WorkIndependently, $updated->fresh()->level);
        $this->assertSame('Built a tracker.', $updated->fresh()->evidence_note);
        $this->assertSame(2, $learner->skills()->count());

        $profiles->removeSkill($updated);

        $this->assertSame($target->id, $learner->skills()->sole()->id);
    }

    public function test_adding_and_updating_a_skill(): void
    {
        $learner = Learner::factory()->create();
        $skill = Skill::query()->where('name', 'Django')->firstOrFail();
        $profiles = app(ProfileService::class);
        $known = $profiles->addSkill($learner, $skill, SkillIntent::Known, SkillLevel::Unknown, 'Built a tracker.');

        $again = $profiles->addSkill($learner, $skill, SkillIntent::Known, SkillLevel::GuideOthers, null);
        $this->assertSame('Built a tracker.', $again->evidence_note);
        $this->assertFalse($profiles->listsElsewhere($known, SkillIntent::Target));

        $profiles->addSkill($learner, $skill, SkillIntent::Target, SkillLevel::Unknown, null);
        $this->assertTrue($profiles->listsElsewhere($known, SkillIntent::Target));

        $profiles->updateSkill($again, SkillIntent::Known, SkillLevel::FollowExample, null);
        $this->assertSame(SkillLevel::FollowExample, $again->fresh()->level);
        $this->assertNull($again->fresh()->evidence_note);
    }

    public function test_context_snapshot(): void
    {
        $learner = Learner::factory()->create([
            'display_name' => 'Fictional Developer',
            'experience_summary' => 'Built a task tracker.',
        ]);
        $django = Skill::query()->where('name', 'Django')->firstOrFail();
        $profiles = app(ProfileService::class);
        $draft = new CvExtractionResult([
            new CvDraftSkill($django->id, 'Django', SkillLevel::WorkIndependently, 'Implemented a Django route.'),
            new CvDraftSkill(null, 'Fictional toolkit', SkillLevel::Unknown, null, SkillIntent::Target),
        ], [], false, null);
        $profiles->confirmDraft($learner, $draft, 'Built a task tracker.');
        $profiles->confirmDraft($learner, $draft, 'Built a task tracker.');

        $this->assertEquals(new LearnerContext(
            $learner->id,
            'Fictional Developer',
            'Built a task tracker.',
            [
                new LearnerSkillSnapshot($django->id, 'Django', SkillLevel::WorkIndependently, SkillIntent::Known, 'Implemented a Django route.'),
                new LearnerSkillSnapshot(null, 'Fictional toolkit', SkillLevel::Unknown, SkillIntent::Target, null),
            ],
        ), $profiles->context($learner));
    }
}
