<?php

declare(strict_types=1);

namespace Tests\Feature\Path;

use App\Data\GapItem;
use App\Data\GapReport;
use App\Data\GoalContext;
use App\Data\LearnerContext;
use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Enums\GapStatus;
use App\Enums\GoalType;
use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;
use App\Enums\SkillLevel;
use App\Services\Capabilities\CapabilityLibrary;
use App\Services\Path\BasicPathGenerator;
use Tests\TestCase;

/**
 * The generator works on DTOs only and touches no table (decision D19).
 */
class BasicPathGeneratorTest extends TestCase
{
    private const OUTCOME = 'Build a Laravel API that lists tasks and accepts a new task.';

    private const DJANGO_EVIDENCE = 'Built REST endpoints with Django REST framework';

    public function test_builder_starts_with_port_exercise(): void
    {
        $result = $this->generate([
            $this->item('http:request-basics', 'REST API', GapStatus::CarriesOver, evidence: self::DJANGO_EVIDENCE, requirementId: 11),
            $this->item('laravel:list-endpoint', 'Laravel', GapStatus::NeedsPractice, requirementId: 12),
        ]);

        $first = $result->steps[0];
        $this->assertSame('laravel:list-endpoint', $first->outcomeKey);
        $this->assertSame('Port a list endpoint you have written before', $first->title);
        $this->assertSame('Create GET /tasks in Laravel.', $first->exercise);
        $this->assertSame('A request returns two example tasks as JSON.', $first->completionCriterion);
        $this->assertSame(20, $first->estimatedMinutes);
        $this->assertSame(12, $first->goalRequirementId);
        $this->assertFalse($first->isOptional);
        $this->assertStringContainsString('Django', $first->rationale);
        $this->assertStringContainsString('Laravel', $first->rationale);
        $this->assertStringNotContainsString('{', $first->rationale);
        $this->assertNotContains('http:request-basics', $this->keys($result->steps));
    }

    public function test_consumer_starts_with_intro(): void
    {
        $result = $this->generate([
            $this->item('http:request-basics', 'REST API', GapStatus::NeedsPractice, evidence: 'Consumed REST APIs from the frontend'),
            $this->item('laravel:list-endpoint', 'Laravel', GapStatus::NeedsPractice),
        ]);

        $this->assertSame('http:request-basics', $result->steps[0]->outcomeKey);
        $this->assertSame(
            'Call a sample endpoint and identify the request method, status and JSON body.',
            $result->steps[0]->exercise,
        );
        $this->assertSame(15, $result->steps[0]->estimatedMinutes);

        $practice = (new CapabilityLibrary)->get('laravel:list-endpoint')->exercises['practice'];
        $this->assertSame('laravel:list-endpoint', $result->steps[1]->outcomeKey);
        $this->assertSame($practice->title, $result->steps[1]->title);
        $this->assertSame($practice->exercise, $result->steps[1]->exercise);
        $this->assertNotSame('Port a list endpoint you have written before', $result->steps[1]->title);
    }

    public function test_uncertain_skipped_question_gives_optional_intro(): void
    {
        $result = $this->generate([
            $this->item('http:request-basics', 'REST API', GapStatus::Uncertain, answer: 'skipped'),
            $this->item('laravel:list-endpoint', 'Laravel', GapStatus::NeedsPractice),
        ]);

        $intro = $result->steps[0];
        $this->assertSame('http:request-basics', $intro->outcomeKey);
        $this->assertTrue($intro->isOptional);
        $this->assertStringStartsWith('Optional: ', $intro->title);
        $this->assertSame(
            'Call a sample endpoint and identify the request method, status and JSON body.',
            $intro->exercise,
        );
        $this->assertFalse($result->steps[1]->isOptional);
    }

    public function test_intro_rationale_includes_learner_evidence(): void
    {
        $result = $this->generate([
            $this->item('http:request-basics', 'REST API', GapStatus::NeedsPractice, evidence: 'Consumed REST APIs from the frontend'),
        ]);

        $this->assertStringContainsString('Consumed REST APIs from the frontend', $result->steps[0]->rationale);
    }

    public function test_optional_intro_rationale_keeps_evidence_after_skipping_the_question(): void
    {
        $result = $this->generate([
            $this->item('http:request-basics', 'REST API', GapStatus::Uncertain, evidence: 'Read JSON responses in the browser.', answer: 'skipped'),
        ]);

        $this->assertTrue($result->steps[0]->isOptional);
        $this->assertStringContainsString('Read JSON responses in the browser.', $result->steps[0]->rationale);
    }

    public function test_intro_without_learner_evidence_keeps_the_generic_rationale(): void
    {
        $result = $this->generate([
            $this->item('http:request-basics', 'REST API', GapStatus::NeedsPractice),
        ]);

        $this->assertSame(
            (new CapabilityLibrary)->get('http:request-basics')->exercises['intro']->rationale,
            $result->steps[0]->rationale,
        );
    }

    public function test_steps_carry_the_template_instructions(): void
    {
        $library = new CapabilityLibrary;
        $port = $this->generate([
            $this->item('http:request-basics', 'REST API', GapStatus::CarriesOver, evidence: self::DJANGO_EVIDENCE),
            $this->item('laravel:list-endpoint', 'Laravel', GapStatus::NeedsPractice),
        ]);
        $practice = $this->generate([
            $this->item('http:request-basics', 'REST API', GapStatus::NeedsPractice),
            $this->item('laravel:list-endpoint', 'Laravel', GapStatus::NeedsPractice),
        ]);

        $list = $library->get('laravel:list-endpoint');
        $this->assertSame($list->exercises['port']->instructions, $port->steps[0]->instructions);
        $this->assertSame($library->get('http:request-basics')->exercises['intro']->instructions, $practice->steps[0]->instructions);
        $this->assertSame($list->exercises['practice']->instructions, $practice->steps[1]->instructions);
        foreach ([...$port->steps, ...$practice->steps] as $step) {
            $this->assertGreaterThanOrEqual(3, count($step->instructions));
            $this->assertLessThanOrEqual(5, count($step->instructions));
        }
    }

    public function test_builder_port_rationale_leads_with_the_target_capability(): void
    {
        $result = $this->generate([
            $this->item('http:request-basics', 'REST API', GapStatus::CarriesOver, evidence: self::DJANGO_EVIDENCE, requirementId: 11),
            $this->item('laravel:list-endpoint', 'Laravel', GapStatus::NeedsPractice, requirementId: 12),
        ]);

        $rationale = $result->steps[0]->rationale;
        $this->assertStringStartsWith('This step unlocks returning JSON from a Laravel route', $rationale);
        $this->assertStringContainsString('Built REST endpoints with Django', $rationale);
        $this->assertGreaterThan(strpos($rationale, 'Laravel'), strpos($rationale, 'Built REST endpoints with Django'));
    }

    public function test_consumer_intro_rationale_puts_the_evidence_after_the_target(): void
    {
        $result = $this->generate([
            $this->item('http:request-basics', 'REST API', GapStatus::NeedsPractice, evidence: 'Consumed REST APIs from the frontend'),
            $this->item('laravel:list-endpoint', 'Laravel', GapStatus::NeedsPractice),
        ]);

        $target = (new CapabilityLibrary)->get('http:request-basics')->exercises['intro']->rationale;
        $rationale = $result->steps[0]->rationale;
        $this->assertStringStartsWith($target.' ', $rationale);
        $this->assertStringContainsString('Consumed REST APIs from the frontend', $rationale);
        $this->assertStringStartsNotWith('Consumed', $rationale);
    }

    public function test_excluded_and_carried_items_get_no_steps(): void
    {
        $result = $this->generate([
            $this->item('http:request-basics', 'REST API', GapStatus::CarriesOver, evidence: self::DJANGO_EVIDENCE),
            $this->item('laravel:list-endpoint', 'Laravel', GapStatus::NeedsPractice),
            $this->item('sql:task-storage', 'SQL', GapStatus::Excluded),
            $this->item('testing:feature-tests', 'Automation Testing', GapStatus::CarriesOver, evidence: 'Wrote PHPUnit suites'),
        ]);

        $this->assertSame(['laravel:list-endpoint'], $this->keys($result->steps));
    }

    public function test_custom_target_step_uses_stated_outcome(): void
    {
        $outcome = 'Build a task list page that updates without reloading.';
        $key = (new CapabilityLibrary)->customFor('htmx', $outcome)->key;
        $item = new GapItem(
            $key, null, 'htmx', 'htmx', SkillLevel::WorkIndependently, 'The stated outcome needs htmx.',
            GapStatus::NeedsPractice, null, null, null, null, true, 21, false,
        );

        $result = (new BasicPathGenerator(new CapabilityLibrary))->generate(
            new GapReport(1, [$item], false, []),
            new GoalContext(1, $outcome, $outcome, GoalType::Project, null),
            $this->learner(),
            LlmFailureReason::Disabled,
        );

        $this->assertCount(1, $result->steps);
        $this->assertSame('custom:htmx', $result->steps[0]->outcomeKey);
        $this->assertSame('htmx', $result->steps[0]->skillLabel);
        $this->assertSame(21, $result->steps[0]->goalRequirementId);
        $this->assertStringContainsString('Build a task list page that updates without reloading', $result->steps[0]->exercise);
    }

    public function test_order_follows_prerequisites(): void
    {
        $result = $this->generate([
            $this->item('auth:restrict-access', 'JWT', GapStatus::NeedsPractice),
            $this->item('laravel:create-endpoint', 'Laravel', GapStatus::NeedsPractice),
            $this->item('laravel:list-endpoint', 'Laravel', GapStatus::NeedsPractice),
            $this->item('http:request-basics', 'REST API', GapStatus::NeedsPractice),
        ]);

        $this->assertSame(
            ['http:request-basics', 'laravel:list-endpoint', 'laravel:create-endpoint', 'auth:restrict-access'],
            $this->keys($result->steps),
        );
    }

    public function test_basic_result_mode_and_reason(): void
    {
        $result = $this->generate(
            [$this->item('laravel:list-endpoint', 'Laravel', GapStatus::NeedsPractice)],
            reason: LlmFailureReason::Transport,
        );

        $this->assertSame(PathGenerationMode::BasicFallback, $result->mode);
        $this->assertSame(LlmFailureReason::Transport, $result->fallbackReason);
    }

    public function test_stack_goal_target_gets_generic_practice_capped_at_30_minutes(): void
    {
        $library = new CapabilityLibrary;
        $generic = $library->genericFor('Docker');
        $item = $this->item($generic->key, 'Docker', GapStatus::NeedsPractice);

        $stack = $this->generate([$item], type: GoalType::Stack);
        $project = $this->generate([$item], type: GoalType::Project);

        $practice = $generic->exercises['practice'];
        $this->assertSame('skill:docker', $stack->steps[0]->outcomeKey);
        $this->assertSame($practice->exercise, $stack->steps[0]->exercise);
        $this->assertSame(30, $stack->steps[0]->estimatedMinutes);
        $this->assertSame($practice->minutes, $project->steps[0]->estimatedMinutes);
        $this->assertStringContainsString('Docker', $stack->steps[0]->rationale);
        $this->assertStringNotContainsString('{skill}', $stack->steps[0]->rationale);
    }

    /**
     * @param  list<GapItem>  $items
     */
    private function generate(
        array $items,
        GoalType $type = GoalType::Project,
        ?LlmFailureReason $reason = LlmFailureReason::Disabled,
    ): PersonalizedPathResult {
        return (new BasicPathGenerator(new CapabilityLibrary))->generate(
            new GapReport(1, $items, false, []),
            new GoalContext(1, self::OUTCOME, self::OUTCOME, $type, null),
            $this->learner(),
            $reason,
        );
    }

    private function item(
        string $key,
        string $label,
        GapStatus $status,
        ?string $evidence = null,
        ?string $answer = null,
        ?int $requirementId = null,
    ): GapItem {
        return new GapItem(
            $key, null, null, $label, SkillLevel::WorkIndependently, 'A reason grounded in the outcome.',
            $status, $evidence, null, $answer === null ? null : 'Have you implemented an endpoint yourself?',
            $answer, true, $requirementId,
        );
    }

    private function learner(): LearnerContext
    {
        return new LearnerContext(1, 'Fictional Learner', null, []);
    }

    /**
     * @param  list<PlannedStep>  $steps
     * @return list<string>
     */
    private function keys(array $steps): array
    {
        return array_map(fn (PlannedStep $step): string => $step->outcomeKey, $steps);
    }
}
