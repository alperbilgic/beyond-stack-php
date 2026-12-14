<?php

declare(strict_types=1);

namespace Tests\Feature\Acceptance;

use App\Enums\SkillLevel;
use App\Models\Learner;
use App\Models\Skill;
use Database\Seeders\SkillCatalogSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class Walkthrough1Test extends TestCase
{
    use RefreshDatabase;

    public function test_a_learner_can_correct_a_cv_match_and_reach_an_exercise_with_unrated_sql(): void
    {
        $this->seed(SkillCatalogSeeder::class);
        Http::fake([])->preventStrayRequests();

        $this->post(route('learners.store'), ['display_name' => 'Fictional CV Learner'])
            ->assertRedirectToRoute('home');
        $learner = Learner::query()->sole();

        $sentinel = 'CVSOURCE-7BD416';
        $cv = <<<TEXT
            Fictional application reference {$sentinel}.
            Django and REST APIs for a community task tracker.
            Used SQL for reports.
            TEXT;

        $this->post(route('profile.import.store'), ['cv_text' => $cv])
            ->assertRedirectToRoute('profile.draft');

        $draft = $this->get(route('profile.draft'))->assertOk();
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8">'.$draft->getContent());
        $xpath = new DOMXPath($document);
        $token = (string) $xpath->evaluate('string(//input[@name="draft_token"]/@value)');
        $matches = [];
        $rows = [];
        foreach ($xpath->query('//input[starts-with(@name, "skills[") and contains(@name, "][name]")]') as $index => $input) {
            $name = $input->getAttribute('value');
            $matches[] = $name;
            $rows[$index] = ['name' => $name === 'Django' ? 'Flask' : $name];
        }
        $this->assertEqualsCanonicalizing(['Django', 'REST API', 'SQL'], $matches);

        $this->post(route('profile.draft.confirm'), ['draft_token' => $token, 'skills' => $rows])
            ->assertRedirectToRoute('goals.create')
            ->assertSessionMissing('cv_draft');

        $outcome = 'Build an in-memory Laravel endpoint that lists tasks';
        $description = $this->post(route('goals.store-description'), ['description' => $outcome]);
        $goal = $learner->goals()->sole();
        $description->assertRedirectToRoute('gap.show', $goal);
        $this->get(route('gap.show', $goal))->assertOk()->assertSeeText($outcome)->assertSeeText('Build my path');

        $this->post(route('path.build', $goal))->assertRedirectToRoute('path.show', $goal);
        $path = $this->get(route('path.show', $goal))->assertOk()->assertSeeTextInOrder([
            'Next exercise', 'Exercise', 'Completion criterion', 'Mark complete',
        ]);
        $path->assertSeeInOrder([
            'id="next-exercise"', 'data-step-mission', 'data-step-criterion', 'data-step-complete-form',
        ], false);

        $sql = Skill::query()->where('name', 'SQL')->sole();
        $this->assertSame(SkillLevel::Unknown, $learner->skills()->where('skill_id', $sql->id)->sole()->level);
        $this->assertEqualsCanonicalizing(
            ['Flask', 'REST API', 'SQL'],
            $learner->skills()->with('skill')->get()->map->label()->all(),
        );
        $this->assertNull(session('cv_draft'));

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $this->assertStringNotContainsString($sentinel, serialize(DB::table($table)->get()->all()), "Raw CV text in {$table}");
        }
    }
}
