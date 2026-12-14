<?php

declare(strict_types=1);

namespace Tests\Feature\Gap;

use App\Data\GapItem;
use App\Data\GapReport;
use App\Enums\GapStatus;
use App\Enums\RequirementSource;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\Skill;
use App\Services\Capabilities\CapabilityLibrary;
use App\Services\Gap\GapEditService;
use App\Services\Gap\GapService;
use Database\Seeders\LearnerSeeder;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GapEditServiceTest extends TestCase
{
    use RefreshDatabase;

    private const TASK_API = 'Build a Laravel API that lists tasks and accepts a new task.';

    private const LIST_ENDPOINT = 'laravel:list-endpoint';

    private const REQUEST_BASICS = 'http:request-basics';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_i_already_know_php_updates_profile_and_gap(): void
    {
        $goal = $this->goal('Write a console script.');
        $learner = $goal->learner()->firstOrFail();
        $php = $this->skill('PHP');
        $key = app(CapabilityLibrary::class)->genericFor($php->name)->key;
        GoalRequirement::factory()->for($goal)->for($php)->create([
            'capability_key' => $key,
            'source' => RequirementSource::Target,
        ]);
        $known = $learner->skills()->create([
            'skill_id' => $php->id,
            'intent' => SkillIntent::Known,
            'level' => SkillLevel::FollowExample,
            'evidence_note' => 'Maintained a PHP console script.',
        ]);
        $this->assertSame(GapStatus::NeedsPractice, $this->item(app(GapService::class)->recalculate($goal), $key)->status);

        $report = app(GapEditService::class)->markKnown($goal, $php, SkillLevel::WorkIndependently);

        $this->assertSame(SkillLevel::WorkIndependently, $known->refresh()->level);
        $this->assertSame('Maintained a PHP console script.', $known->evidence_note);
        $this->assertSame(GapStatus::CarriesOver, $this->item($report, $key)->status);
    }

    public function test_exclude_goal_only_requirement_keeps_profile(): void
    {
        $this->seed(LearnerSeeder::class);
        $learner = Learner::query()->where('slug', 'django-api-builder')->firstOrFail();
        $goal = $this->goal('Build a Laravel API that lists tasks and stores them in a relational database.', $learner);
        $sql = $learner->skills()->where('skill_id', $this->skill('SQL')->id)->firstOrFail();
        $profileSkill = $sql->getAttributes();
        $requirement = $this->requirement($goal, 'sql:task-storage');

        $result = app(GapEditService::class)->exclude($requirement);

        $this->assertFalse($result->wasEssential);
        $this->assertSame(GapStatus::Excluded, $this->item($result->report, 'sql:task-storage')->status);
        $this->assertSame(GapStatus::Excluded, $requirement->refresh()->gap_status);
        $this->assertSame($profileSkill, $sql->refresh()->getAttributes());
    }

    public function test_exclude_essential_warns_with_affected_part(): void
    {
        $requirement = $this->requirement($this->goal(self::TASK_API), self::LIST_ENDPOINT);

        $result = app(GapEditService::class)->exclude($requirement);

        $this->assertTrue($result->wasEssential);
        $this->assertSame('lists tasks', $result->affectedOutcomePart);
        $this->assertSame(GapStatus::Excluded, $this->item($result->report, self::LIST_ENDPOINT)->status);
    }

    #[DataProvider('outcomeParts')]
    public function test_exclusion_uses_the_matching_outcome_phrase(string $outcome, ?string $expected): void
    {
        $requirement = $this->requirement($this->goal($outcome), self::LIST_ENDPOINT);

        $result = app(GapEditService::class)->exclude($requirement);

        $this->assertSame($expected, $result->affectedOutcomePart);
    }

    /** @return array<string, array{string, ?string}> */
    public static function outcomeParts(): array
    {
        return [
            'whole word and original case' => ['Build an API with blacklisted fields that LISTS overdue tasks, ordered by date.', 'LISTS overdue tasks'],
            'semicolon' => ['Build an API that lists tasks; filter by date.', 'lists tasks'],
            'period' => ['Build an API that lists tasks. Display the results.', 'lists tasks'],
            'end of text' => ['Build an API that lists active tasks', 'lists active tasks'],
            'prerequisite without a keyword' => ['Build a project that accepts a new task.', null],
        ];
    }

    public function test_restore_and_narrow(): void
    {
        $goal = $this->goal('Build a Laravel API that lists tasks and stores them in a relational database.');
        $requirement = $this->requirement($goal, self::LIST_ENDPOINT);
        $edits = app(GapEditService::class);
        $edits->exclude($requirement);

        $restored = $edits->restore($requirement);

        $this->assertSame(GapStatus::NeedsPractice, $this->item($restored, self::LIST_ENDPOINT)->status);
        $this->assertSame(GapStatus::NeedsPractice, $requirement->refresh()->gap_status);

        $outcome = 'Build a Laravel API that accepts a new task.';
        $narrowed = $edits->narrowOutcome($goal, $outcome);

        $this->assertSame($outcome, $goal->refresh()->agreed_outcome);
        $this->assertNotNull($narrowed->byKey('laravel:create-endpoint'));
        $this->assertNull($narrowed->byKey('sql:task-storage'));
    }

    public function test_also_learn_automated_testing_adds_target(): void
    {
        $goal = $this->goal(self::TASK_API);
        $skill = $this->skill('Automation Testing');
        $edits = app(GapEditService::class);

        $report = $edits->addTarget($goal, $skill);

        $key = 'testing:feature-tests';
        $item = $this->item($report, $key);
        $this->assertSame(GapStatus::NeedsPractice, $item->status);
        $this->assertSame($skill->id, $item->skillId);
        $this->assertSame(RequirementSource::Added, $goal->requirements()->findOrFail($item->requirementId)->source);

        $repeated = $edits->addTarget($goal, $skill);

        $this->assertSame($item->requirementId, $this->item($repeated, $key)->requirementId);
        $this->assertSame(1, $goal->requirements()->where('capability_key', $key)->count());
    }

    public function test_add_target_reuses_the_existing_selected_skill_requirement(): void
    {
        $goal = $this->goal(self::TASK_API);
        $skill = $this->skill('Automation Testing');
        $key = app(CapabilityLibrary::class)->genericFor($skill->name)->key;
        $target = GoalRequirement::factory()->for($goal)->for($skill)->create([
            'capability_key' => $key,
            'source' => RequirementSource::Target,
        ]);

        $report = app(GapEditService::class)->addTarget($goal, $skill);

        $this->assertSame(1, $goal->requirements()->where('skill_id', $skill->id)->count());
        $this->assertSame($target->id, $this->item($report, $key)->requirementId);
        $this->assertSame(RequirementSource::Target, $target->refresh()->source);
    }

    public function test_add_target_keeps_an_existing_outcome_requirement_after_narrowing(): void
    {
        $goal = $this->goal('Write automated testing for the console script.');
        $key = 'testing:feature-tests';
        $requirement = $this->requirement($goal, $key);
        $edits = app(GapEditService::class);

        $edits->addTarget($goal, $this->skill('Automation Testing'));
        $narrowed = $edits->narrowOutcome($goal, 'Write a console script.');

        $this->assertSame($requirement->id, $this->item($narrowed, $key)->requirementId);
        $this->assertSame(RequirementSource::Added, $requirement->refresh()->source);
    }

    public function test_add_target_uses_a_generic_capability_for_a_manual_draft(): void
    {
        $goal = Goal::factory()->create(['agreed_outcome' => null]);
        $docker = $this->skill('Docker');

        $report = app(GapEditService::class)->addTarget($goal, $docker);

        $item = $this->item($report, 'skill:docker');
        $this->assertSame($docker->id, $item->skillId);
        $this->assertSame(GapStatus::NeedsPractice, $item->status);
    }

    public function test_clarification_answer_and_skip(): void
    {
        $goal = $this->goal(self::TASK_API);
        $goal->learner()->firstOrFail()->skills()->create([
            'skill_id' => $this->skill('REST API')->id,
            'intent' => SkillIntent::Known,
            'level' => SkillLevel::Unknown,
        ]);
        $requirement = $this->requirement($goal, self::REQUEST_BASICS);
        $edits = app(GapEditService::class);

        $yes = $this->item($edits->answerClarification($requirement, true), self::REQUEST_BASICS);
        $this->assertSame(GapStatus::CarriesOver, $yes->status);
        $this->assertSame('yes', $requirement->refresh()->clarification_answer);

        $no = $this->item($edits->answerClarification($requirement, false), self::REQUEST_BASICS);
        $this->assertSame(GapStatus::NeedsPractice, $no->status);
        $this->assertSame('no', $requirement->refresh()->clarification_answer);

        $skipped = $this->item($edits->skipClarification($requirement), self::REQUEST_BASICS);
        $this->assertSame(GapStatus::Uncertain, $skipped->status);
        $this->assertSame('skipped', $requirement->refresh()->clarification_answer);
    }

    private function goal(string $outcome, ?Learner $learner = null): Goal
    {
        return Goal::factory()->for($learner ?? Learner::factory())->create([
            'raw_input' => $outcome,
            'agreed_outcome' => $outcome,
        ]);
    }

    private function requirement(Goal $goal, string $key): GoalRequirement
    {
        app(GapService::class)->recalculate($goal);

        return $goal->requirements()->where('capability_key', $key)->firstOrFail();
    }

    private function skill(string $name): Skill
    {
        return Skill::query()->where('name', $name)->firstOrFail();
    }

    private function item(GapReport $report, string $key): GapItem
    {
        $item = $report->byKey($key);
        $this->assertNotNull($item, "Gap item [{$key}] is missing.");

        return $item;
    }
}
