<?php

declare(strict_types=1);

namespace Tests\Unit\Llm;

use App\Data\GapItem;
use App\Data\GapReport;
use App\Enums\GapStatus;
use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;
use App\Enums\SkillLevel;
use App\Services\Llm\LlmResponseValidator;
use App\Services\Llm\LlmUnavailableException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

class LlmResponseValidatorTest extends TestCase
{
    private const CATALOG = [['id' => 42, 'name' => 'Laravel', 'parent_id' => null]];

    private const INSTRUCTIONS = [
        'Define a GET /tasks route that handles incoming requests.',
        'Return a JSON response containing two example task items.',
        'Send a request to GET /tasks locally and verify the JSON body.',
    ];

    public function test_valid_cv_extraction_builds_a_typed_result(): void
    {
        $result = (new LlmResponseValidator)->cvExtraction($this->cvExtraction(), self::CATALOG);

        $this->assertFalse($result->usedFallback);
        $this->assertNull($result->fallbackReason);
        $this->assertSame(42, $result->skills[0]->skillId);
        $this->assertSame(SkillLevel::Unknown, $result->skills[0]->suggestedLevel);
        $this->assertSame(['Maintained a task tracker.'], $result->experienceNotes);
    }

    public function test_cv_extraction_rejects_an_invalid_skill_level(): void
    {
        $validator = new LlmResponseValidator;
        $response = $this->cvExtraction();
        $response->skills[0]->suggestedLevel = 'expert';

        $this->assertInvalidResponse(fn () => $validator->cvExtraction($response, self::CATALOG));
    }

    public function test_cv_extraction_rejects_an_object_in_place_of_a_list(): void
    {
        $validator = new LlmResponseValidator;
        $response = $this->cvExtraction();
        $response->experienceNotes = new stdClass;

        $this->assertInvalidResponse(fn () => $validator->cvExtraction($response, self::CATALOG));
    }

    public function test_valid_step_keeps_its_requirement_and_personalized_mode(): void
    {
        $result = (new LlmResponseValidator)->personalizedPath($this->path(), $this->gap());

        $this->assertSame(PathGenerationMode::Personalized, $result->mode);
        $this->assertNull($result->fallbackReason);
        $this->assertSame('laravel:list-endpoint', $result->steps[0]->outcomeKey);
        $this->assertSame(3, $result->steps[0]->goalRequirementId);
        $this->assertSame(20, $result->steps[0]->estimatedMinutes);
    }

    public function test_path_step_with_unknown_outcome_key_throws_invalid_response(): void
    {
        $validator = new LlmResponseValidator;
        $response = $this->path();
        $response->steps[0]->outcomeKey = 'laravel:unknown';

        $this->assertInvalidResponse(fn () => $validator->personalizedPath($response, $this->gap()));
    }

    public function test_path_step_with_unrelated_requirement_id_throws_invalid_response(): void
    {
        $validator = new LlmResponseValidator;
        $response = $this->path();
        $response->steps[0]->goalRequirementId = 99;

        $this->assertInvalidResponse(fn () => $validator->personalizedPath($response, $this->gap()));
    }

    public function test_valid_step_keeps_three_instructions(): void
    {
        $result = (new LlmResponseValidator)->personalizedPath($this->path(), $this->gap());

        $this->assertSame(self::INSTRUCTIONS, $result->steps[0]->instructions);
    }

    public function test_valid_step_keeps_five_instructions(): void
    {
        $response = $this->path();
        $five = [...self::INSTRUCTIONS, 'Confirm both example tasks appear in the payload.', 'Commit the route.'];
        $response->steps[0]->instructions = $five;

        $result = (new LlmResponseValidator)->personalizedPath($response, $this->gap());

        $this->assertSame($five, $result->steps[0]->instructions);
    }

    public function test_unicode_padding_around_instructions_is_trimmed(): void
    {
        $response = $this->path();
        $response->steps[0]->instructions = ["\u{00A0}Do x\u{00A0}", "\u{3000}Do y\0", "\0\tDo z\u{FEFF}"];

        $result = (new LlmResponseValidator)->personalizedPath($response, $this->gap());

        $this->assertSame(['Do x', 'Do y', 'Do z'], $result->steps[0]->instructions);
    }

    public function test_path_step_without_instructions_throws_invalid_response(): void
    {
        $validator = new LlmResponseValidator;
        $response = $this->path();
        unset($response->steps[0]->instructions);

        $this->assertInvalidResponse(fn () => $validator->personalizedPath($response, $this->gap()));
    }

    #[DataProvider('invalidInstructions')]
    public function test_path_step_with_invalid_instructions_throws_invalid_response(mixed $instructions): void
    {
        $validator = new LlmResponseValidator;
        $response = $this->path();
        $response->steps[0]->instructions = $instructions;

        $this->assertInvalidResponse(fn () => $validator->personalizedPath($response, $this->gap()));
    }

    public static function invalidInstructions(): array
    {
        return [
            'a string' => ['Do x'],
            'null' => [null],
            'an object' => [(object) ['a' => 'Do x', 'b' => 'Do y', 'c' => 'Do z']],
            'integers' => [[1, 2, 3]],
            'a blank entry' => [['Do x', ' ', 'Do z']],
            'two entries' => [['Do x', 'Do y']],
            'six entries' => [['Do a', 'Do b', 'Do c', 'Do d', 'Do e', 'Do f']],
            'numbered with dots' => [['1. Do x', '2. Do y', '3. Do z']],
            'numbered with parentheses' => [['1) Do x', '2) Do y', '3) Do z']],
            'bulleted' => [['- Do x', '* Do y', 'Do z']],
            'numbered without a space' => [['1.Do x', 'Do y', 'Do z']],
            'parenthesized number' => [['(1) Do x', 'Do y', 'Do z']],
            'dashed without a space' => [['-Do x', 'Do y', 'Do z']],
            'a bullet character' => [['• Do x', 'Do y', 'Do z']],
            'a bullet character without a space' => [['Do x', '•Do y', 'Do z']],
            'an en dash bullet' => [['Do x', 'Do y', '– Do z']],
            'a non-breaking space only' => [['Do x', "\u{00A0}", 'Do z']],
            'a NUL only' => [['Do x', "\0", 'Do z']],
            'a NUL before a number' => [["\0".'1. Do x', 'Do y', 'Do z']],
            'a NUL before a bullet' => [['Do x', "\0- Do y", 'Do z']],
            'a non-breaking space before a number' => [["\u{00A0}1. Do x", 'Do y', 'Do z']],
        ];
    }

    #[DataProvider('invalidMinutes')]
    public function test_path_step_minutes_out_of_range_throws_invalid_response(mixed $minutes): void
    {
        $validator = new LlmResponseValidator;
        $response = $this->path();
        $response->steps[0]->estimatedMinutes = $minutes;

        $this->assertInvalidResponse(fn () => $validator->personalizedPath($response, $this->gap()));
    }

    public static function invalidMinutes(): array
    {
        return ['zero' => [0], 'over limit' => [241], 'numeric string' => ['20']];
    }

    #[DataProvider('emptyFields')]
    public function test_empty_required_field_throws_invalid_response(string $field, string $value): void
    {
        $validator = new LlmResponseValidator;
        $response = $this->path();
        $response->steps[0]->{$field} = $value;

        $this->assertInvalidResponse(fn () => $validator->personalizedPath($response, $this->gap()));
    }

    public static function emptyFields(): array
    {
        return ['empty title' => ['title', ''], 'blank criterion' => ['completionCriterion', '  ']];
    }

    public function test_missing_nullable_field_throws_invalid_response(): void
    {
        $validator = new LlmResponseValidator;
        $response = $this->cvExtraction();
        unset($response->skills[0]->evidence);

        $this->assertInvalidResponse(fn () => $validator->cvExtraction($response, self::CATALOG));
    }

    private function assertInvalidResponse(\Closure $call): void
    {
        try {
            $call();
            $this->fail('Expected LlmUnavailableException');
        } catch (LlmUnavailableException $exception) {
            $this->assertSame(LlmFailureReason::InvalidResponse, $exception->reason);
        }
    }

    private function cvExtraction(): stdClass
    {
        return (object) [
            'skills' => [(object) [
                'skillId' => 42,
                'name' => 'Laravel',
                'suggestedLevel' => 'unknown',
                'evidence' => null,
                'intent' => 'known',
            ]],
            'experienceNotes' => ['Maintained a task tracker.'],
            'usedFallback' => false,
            'fallbackReason' => null,
        ];
    }

    private function gap(): GapReport
    {
        return new GapReport(1, [new GapItem(
            capabilityKey: 'laravel:list-endpoint',
            skillId: 42,
            customSkillName: null,
            skillLabel: 'Laravel',
            requiredLevel: SkillLevel::WorkIndependently,
            reason: 'The API needs a list endpoint.',
            status: GapStatus::NeedsPractice,
            evidence: null,
            skipReason: null,
            clarificationQuestion: null,
            clarificationAnswer: null,
            isEssential: true,
            requirementId: 3,
        )], false, []);
    }

    private function path(): stdClass
    {
        return (object) [
            'steps' => [(object) [
                'outcomeKey' => 'laravel:list-endpoint',
                'skillLabel' => 'Laravel',
                'title' => 'Build a list endpoint',
                'exercise' => 'Create GET /tasks in Laravel.',
                'rationale' => 'Practice returning resources from a route.',
                'estimatedMinutes' => 20,
                'completionCriterion' => 'A request returns two example tasks as JSON.',
                'goalRequirementId' => 3,
                'isOptional' => false,
                'instructions' => self::INSTRUCTIONS,
            ]],
            'mode' => 'personalized',
            'fallbackReason' => null,
        ];
    }
}
