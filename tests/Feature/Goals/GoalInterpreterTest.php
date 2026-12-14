<?php

declare(strict_types=1);

namespace Tests\Feature\Goals;

use App\Data\CvExtractionResult;
use App\Data\GapReport;
use App\Data\GoalContext;
use App\Data\GoalInterpretationResult;
use App\Data\LearnerContext;
use App\Data\PersonalizedPathResult;
use App\Enums\GoalType;
use App\Enums\InterpretationMode;
use App\Enums\LlmFailureReason;
use App\Models\Skill;
use App\Services\Goals\GoalInterpreter;
use App\Services\Llm\LlmClientInterface;
use App\Services\Llm\LlmUnavailableException;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class GoalInterpreterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_llm_off_laravel_gets_basic_suggestion(): void
    {
        $laravel = Skill::query()->where('name', 'Laravel')->firstOrFail();

        $result = $this->interpreter()->interpret('I want to learn Laravel', [$laravel]);

        $this->assertSame('I want to learn Laravel', $result->rawGoal);
        $this->assertSame('Build a Laravel API that lists tasks and accepts a new task.', $result->suggestedOutcome);
        $this->assertSame(InterpretationMode::Basic, $result->mode);
        $this->assertSame(LlmFailureReason::Disabled, $result->fallbackReason);
        $this->assertFalse($result->isConcrete);
        $this->assertSame([4], $result->targetSkillIds);
        $this->assertSame(GoalType::Stack, $result->goalType);
        $this->assertNull($result->scopeNotes);
    }

    public function test_concrete_goal_is_detected_and_kept(): void
    {
        $input = 'Build a Laravel API that lists tasks';

        $result = $this->interpreter()->interpret($input, []);

        $this->assertSame($input, $result->rawGoal);
        $this->assertTrue($result->isConcrete);
        $this->assertSame($input, $result->suggestedOutcome);
        $this->assertSame(GoalType::Project, $result->goalType);
        $this->assertSame(InterpretationMode::Basic, $result->mode);
        $this->assertSame(LlmFailureReason::Disabled, $result->fallbackReason);
        $this->assertContains(4, $result->targetSkillIds);
    }

    public function test_role_goal_type(): void
    {
        $input = 'Become a backend developer';

        $result = $this->interpreter()->interpret($input, []);

        $this->assertSame(GoalType::Role, $result->goalType);
        $this->assertSame($input, $result->rawGoal);
        $this->assertFalse($result->isConcrete);
        $this->assertNull($result->suggestedOutcome);
        $this->assertSame(InterpretationMode::Manual, $result->mode);
        $this->assertSame(LlmFailureReason::Disabled, $result->fallbackReason);
    }

    public function test_llm_result_used_when_valid(): void
    {
        $laravel = Skill::query()->where('name', 'Laravel')->firstOrFail();
        $sql = Skill::query()->where('name', 'SQL')->firstOrFail();

        $fake = FakeLlmClient::bind()->willInterpret(new GoalInterpretationResult(
            rawGoal: 'Learn Laravel for backend APIs',
            suggestedOutcome: 'Build a Laravel task API backed by SQLite.',
            goalType: GoalType::Project,
            targetSkillIds: [$laravel->id, $sql->id],
            isConcrete: false,
            scopeNotes: 'Skip frontend styling.',
            mode: InterpretationMode::Llm,
            fallbackReason: null,
        ));

        $result = $this->interpreter()->interpret('Learn Laravel for backend APIs', [$laravel]);

        $this->assertSame(1, $fake->calls('interpretGoal'));
        $this->assertSame('Learn Laravel for backend APIs', $result->rawGoal);
        $this->assertSame('Build a Laravel task API backed by SQLite.', $result->suggestedOutcome);
        $this->assertSame(GoalType::Project, $result->goalType);
        $this->assertSame([$laravel->id, $sql->id], $result->targetSkillIds);
        $this->assertFalse($result->isConcrete);
        $this->assertSame('Skip frontend styling.', $result->scopeNotes);
        $this->assertSame(InterpretationMode::Llm, $result->mode);
        $this->assertNull($result->fallbackReason);
    }

    public function test_llm_failure_keeps_text_and_still_offers_basic_suggestion(): void
    {
        FakeLlmClient::bind()->failWith(LlmFailureReason::ForcedOutage);

        $recognized = $this->interpreter()->interpret('I want to learn Laravel', []);

        $this->assertSame('I want to learn Laravel', $recognized->rawGoal);
        $this->assertSame(InterpretationMode::Basic, $recognized->mode);
        $this->assertSame(LlmFailureReason::ForcedOutage, $recognized->fallbackReason);
        $this->assertSame('Build a Laravel API that lists tasks and accepts a new task.', $recognized->suggestedOutcome);
        $this->assertSame([4], $recognized->targetSkillIds);

        $unrecognized = $this->interpreter()->interpret('Explore compiler internals', []);

        $this->assertSame('Explore compiler internals', $unrecognized->rawGoal);
        $this->assertSame(InterpretationMode::Manual, $unrecognized->mode);
        $this->assertSame(LlmFailureReason::ForcedOutage, $unrecognized->fallbackReason);
        $this->assertNull($unrecognized->suggestedOutcome);
        $this->assertSame([], $unrecognized->targetSkillIds);
        $this->assertSame(GoalType::Stack, $unrecognized->goalType);
    }

    #[DataProvider('invalidLlmResults')]
    public function test_invalid_llm_output_falls_back_with_invalid_response_reason(GoalInterpretationResult $invalid): void
    {
        FakeLlmClient::bind()->willInterpret($invalid);
        $laravel = Skill::query()->where('name', 'Laravel')->firstOrFail();

        $result = $this->interpreter()->interpret('I want to learn Laravel', [$laravel]);

        $this->assertSame(InterpretationMode::Basic, $result->mode);
        $this->assertSame(LlmFailureReason::InvalidResponse, $result->fallbackReason);
        $this->assertSame('I want to learn Laravel', $result->rawGoal);
        $this->assertSame('Build a Laravel API that lists tasks and accepts a new task.', $result->suggestedOutcome);
        $this->assertSame([4], $result->targetSkillIds);
    }

    /**
     * @return array<string, array{GoalInterpretationResult}>
     */
    public static function invalidLlmResults(): array
    {
        return [
            'unknown catalog skill id' => [new GoalInterpretationResult(
                rawGoal: 'I want to learn Laravel',
                suggestedOutcome: 'Build a Laravel API.',
                goalType: GoalType::Project,
                targetSkillIds: [999999],
                isConcrete: false,
                scopeNotes: null,
                mode: InterpretationMode::Llm,
                fallbackReason: null,
            )],
            'non-llm mode' => [new GoalInterpretationResult(
                rawGoal: 'I want to learn Laravel',
                suggestedOutcome: 'Build a Laravel API.',
                goalType: GoalType::Project,
                targetSkillIds: [4],
                isConcrete: false,
                scopeNotes: null,
                mode: InterpretationMode::Basic,
                fallbackReason: null,
            )],
            'non-null fallback reason' => [new GoalInterpretationResult(
                rawGoal: 'I want to learn Laravel',
                suggestedOutcome: 'Build a Laravel API.',
                goalType: GoalType::Project,
                targetSkillIds: [4],
                isConcrete: false,
                scopeNotes: null,
                mode: InterpretationMode::Llm,
                fallbackReason: LlmFailureReason::Transport,
            )],
            'blank suggested outcome' => [new GoalInterpretationResult(
                rawGoal: 'I want to learn Laravel',
                suggestedOutcome: '   ',
                goalType: GoalType::Project,
                targetSkillIds: [4],
                isConcrete: false,
                scopeNotes: null,
                mode: InterpretationMode::Llm,
                fallbackReason: null,
            )],
            'concrete with null outcome' => [new GoalInterpretationResult(
                rawGoal: 'I want to learn Laravel',
                suggestedOutcome: null,
                goalType: GoalType::Project,
                targetSkillIds: [4],
                isConcrete: true,
                scopeNotes: null,
                mode: InterpretationMode::Llm,
                fallbackReason: null,
            )],
            'blank scope notes' => [new GoalInterpretationResult(
                rawGoal: 'I want to learn Laravel',
                suggestedOutcome: 'Build a Laravel API.',
                goalType: GoalType::Project,
                targetSkillIds: [4],
                isConcrete: false,
                scopeNotes: '   ',
                mode: InterpretationMode::Llm,
                fallbackReason: null,
            )],
        ];
    }

    public function test_interpreter_passes_catalog_and_selected_skills_to_llm(): void
    {
        $laravel = Skill::query()->where('name', 'Laravel')->firstOrFail();
        $nonCatalog = Skill::factory()->create([
            'id' => 9999,
            'name' => 'Private Skill',
            'parent_id' => null,
            'is_catalog' => false,
        ]);

        $captured = new class
        {
            public string $rawGoal = '';

            /** @var list<array{id: int, name: string, parent_id: ?int}> */
            public array $selectedSkills = [];

            /** @var list<array{id: int, name: string, parent_id: ?int}> */
            public array $catalogSkills = [];
        };

        app()->instance(LlmClientInterface::class, new class($captured) implements LlmClientInterface
        {
            public function __construct(private readonly object $captured) {}

            public function extractProfileFromCv(string $cvText, array $catalogSkills): CvExtractionResult
            {
                throw new LlmUnavailableException(LlmFailureReason::Disabled);
            }

            public function interpretGoal(string $rawGoal, array $selectedSkills, array $catalogSkills): GoalInterpretationResult
            {
                $this->captured->rawGoal = $rawGoal;
                $this->captured->selectedSkills = $selectedSkills;
                $this->captured->catalogSkills = $catalogSkills;

                return new GoalInterpretationResult(
                    rawGoal: $rawGoal,
                    suggestedOutcome: 'Build a Laravel API that lists tasks.',
                    goalType: GoalType::Project,
                    targetSkillIds: [4],
                    isConcrete: false,
                    scopeNotes: null,
                    mode: InterpretationMode::Llm,
                    fallbackReason: null,
                );
            }

            public function personalizePath(LearnerContext $context, GoalContext $goal, GapReport $gap): PersonalizedPathResult
            {
                throw new LlmUnavailableException(LlmFailureReason::Disabled);
            }
        });

        $this->interpreter()->interpret('I want to learn Laravel', [$laravel, $laravel]);

        $this->assertSame('I want to learn Laravel', $captured->rawGoal);
        $this->assertSame([
            ['id' => 4, 'name' => 'Laravel', 'parent_id' => 1],
        ], $captured->selectedSkills);
        $this->assertCount(100, $captured->catalogSkills);
        $this->assertContains(['id' => 4, 'name' => 'Laravel', 'parent_id' => 1], $captured->catalogSkills);
        $this->assertNotContains($nonCatalog->id, array_column($captured->catalogSkills, 'id'));
    }

    private function interpreter(): GoalInterpreter
    {
        return app(GoalInterpreter::class);
    }
}
