<?php

declare(strict_types=1);

namespace Tests\Unit\Data;

use App\Data\CvDraftSkill;
use App\Data\CvExtractionResult;
use App\Data\GapItem;
use App\Data\GapReport;
use App\Data\GoalContext;
use App\Data\GoalInterpretationResult;
use App\Data\LearnerContext;
use App\Data\LearnerSkillSnapshot;
use App\Data\PathRevisionPreview;
use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Data\ProgressSummary;
use App\Data\RevisedStep;
use App\Enums\GapStatus;
use App\Enums\GoalType;
use App\Enums\InterpretationMode;
use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use PHPUnit\Framework\TestCase;

class DtoRoundTripTest extends TestCase
{
    public function test_cv_draft_skill_round_trips(): void
    {
        $skill = new CvDraftSkill(12, 'Django', SkillLevel::WorkIndependently, 'Built REST endpoints', SkillIntent::Target);

        $this->assertEquals($skill, CvDraftSkill::fromArray($skill->toArray()));
        $this->assertSame('work_independently', $skill->toArray()['suggestedLevel']);
    }

    public function test_cv_draft_skill_intent_defaults_to_known(): void
    {
        $skill = new CvDraftSkill(null, 'Rust', SkillLevel::Unknown, null);
        $data = $skill->toArray();
        unset($data['intent']);

        $this->assertSame(SkillIntent::Known, $skill->intent);
        $this->assertEquals($skill, CvDraftSkill::fromArray($data));
    }

    public function test_cv_extraction_result_round_trips(): void
    {
        $result = new CvExtractionResult(
            [
                new CvDraftSkill(1, 'Python', SkillLevel::WorkIndependently, null),
                new CvDraftSkill(null, 'Haskell', SkillLevel::FollowExample, 'Hobby project', SkillIntent::Target),
            ],
            ['Four years of API work'],
            true,
            LlmFailureReason::Disabled,
        );

        $this->assertEquals($result, CvExtractionResult::fromArray($result->toArray()));
    }

    public function test_goal_interpretation_result_round_trips(): void
    {
        $result = new GoalInterpretationResult(
            'Learn Laravel',
            'Build a Laravel API that lists tasks and accepts a new task.',
            GoalType::Stack,
            [3, 5],
            true,
            null,
            InterpretationMode::Basic,
            LlmFailureReason::ForcedOutage,
        );

        $this->assertEquals($result, GoalInterpretationResult::fromArray($result->toArray()));

        $llm = new GoalInterpretationResult('Ship it', null, GoalType::Project, [], false, 'Narrow it', InterpretationMode::Llm, null);
        $this->assertEquals($llm, GoalInterpretationResult::fromArray($llm->toArray()));
    }

    public function test_learner_skill_snapshot_round_trips(): void
    {
        $snapshot = new LearnerSkillSnapshot(4, 'SQL', SkillLevel::FollowExample, SkillIntent::Known, 'Wrote queries');

        $this->assertEquals($snapshot, LearnerSkillSnapshot::fromArray($snapshot->toArray()));
    }

    public function test_learner_context_round_trips(): void
    {
        $context = new LearnerContext(1, 'Django API Builder', 'Built REST APIs', [
            new LearnerSkillSnapshot(4, 'SQL', SkillLevel::WorkIndependently, SkillIntent::Known, null),
            new LearnerSkillSnapshot(null, 'Authentication', SkillLevel::Unknown, SkillIntent::Target, null),
        ]);

        $this->assertEquals($context, LearnerContext::fromArray($context->toArray()));
    }

    public function test_goal_context_round_trips(): void
    {
        $goal = new GoalContext(9, 'Learn Laravel', 'Build a task API', GoalType::Role, 'Only the API');

        $this->assertEquals($goal, GoalContext::fromArray($goal->toArray()));
    }

    public function test_gap_item_round_trips(): void
    {
        $item = $this->gapItem('laravel:list-endpoint', GapStatus::NeedsPractice);

        $this->assertEquals($item, GapItem::fromArray($item->toArray()));

        $custom = new GapItem(
            'custom:auth', null, 'Authentication', 'Authentication', SkillLevel::FollowExample, 'Needed', GapStatus::Excluded,
            null, 'Not now', 'Have you used tokens?', 'no', false, null, false,
        );
        $this->assertEquals($custom, GapItem::fromArray($custom->toArray()));
    }

    public function test_gap_report_round_trips_with_two_items(): void
    {
        $report = new GapReport(3, [
            $this->gapItem('http:request-basics', GapStatus::CarriesOver),
            $this->gapItem('laravel:list-endpoint', GapStatus::Uncertain),
        ], false, ['REST API at work_independently']);

        $this->assertEquals($report, GapReport::fromArray($report->toArray()));
    }

    public function test_planned_step_round_trips(): void
    {
        $step = $this->plannedStep('laravel:list-endpoint');

        $this->assertEquals($step, PlannedStep::fromArray($step->toArray()));

        $optional = new PlannedStep('http:request-basics', 'REST API', 'Call', 'Call it', 'Why', 15, 'Done', null, true);
        $this->assertEquals($optional, PlannedStep::fromArray($optional->toArray()));
    }

    public function test_planned_step_round_trips_with_instructions(): void
    {
        $step = new PlannedStep(
            'laravel:list-endpoint', 'Laravel', 'Build a list endpoint', 'Create GET /tasks in Laravel.', 'Why', 20,
            'A request returns two example tasks as JSON.', 31, false,
            ['Define a GET /tasks route.', 'Return two example tasks as JSON.', 'Request GET /tasks and check the JSON body.'],
        );

        $array = $step->toArray();

        $this->assertSame($step->instructions, $array['instructions']);
        $this->assertEquals($step, PlannedStep::fromArray($array));
    }

    public function test_planned_step_from_array_without_instructions_gives_an_empty_list(): void
    {
        $array = $this->plannedStep('laravel:list-endpoint')->toArray();
        unset($array['instructions']);

        $this->assertSame([], PlannedStep::fromArray($array)->instructions);
    }

    public function test_personalized_path_result_round_trips(): void
    {
        $result = $this->pathResult();

        $this->assertEquals($result, PersonalizedPathResult::fromArray($result->toArray()));

        $fallback = new PersonalizedPathResult([], PathGenerationMode::BasicFallback, LlmFailureReason::Transport);
        $this->assertEquals($fallback, PersonalizedPathResult::fromArray($fallback->toArray()));
    }

    public function test_revised_step_round_trips(): void
    {
        $revised = new RevisedStep(42, $this->plannedStep('sql:task-storage'));

        $this->assertEquals($revised, RevisedStep::fromArray($revised->toArray()));
    }

    public function test_path_revision_preview_round_trips_with_a_revised_step(): void
    {
        $preview = new PathRevisionPreview(
            5,
            $this->pathResult(),
            [$this->plannedStep('auth:restrict-access')],
            [11, 12],
            [new RevisedStep(13, $this->plannedStep('laravel:list-endpoint'))],
            [10],
        );

        $this->assertEquals($preview, PathRevisionPreview::fromArray($preview->toArray()));
        $this->assertFalse($preview->isEmpty());
    }

    public function test_path_revision_preview_is_empty_without_changes(): void
    {
        $preview = new PathRevisionPreview(5, $this->pathResult(), [], [], [], [10, 11]);

        $this->assertTrue($preview->isEmpty());
    }

    public function test_progress_summary_round_trips(): void
    {
        $summary = new ProgressSummary([1, 2], 3, 40, 75, false);

        $this->assertEquals($summary, ProgressSummary::fromArray($summary->toArray()));

        $done = new ProgressSummary([1, 2, 3], null, 0, 75, true);
        $this->assertEquals($done, ProgressSummary::fromArray($done->toArray()));
    }

    private function gapItem(string $key, GapStatus $status): GapItem
    {
        return new GapItem(
            $key, 7, null, 'REST API', SkillLevel::WorkIndependently, 'The outcome needs it', $status,
            'Implemented REST endpoints', null, null, null, true, 21,
        );
    }

    private function plannedStep(string $key): PlannedStep
    {
        return new PlannedStep(
            $key, 'Laravel', 'Port a list endpoint you have written before', 'Create GET /tasks in Laravel.',
            'You built endpoints in Django.', 20, 'A request returns two example tasks as JSON.', 31,
        );
    }

    private function pathResult(): PersonalizedPathResult
    {
        return new PersonalizedPathResult(
            [$this->plannedStep('laravel:list-endpoint'), $this->plannedStep('laravel:create-endpoint')],
            PathGenerationMode::Personalized,
            null,
        );
    }
}
