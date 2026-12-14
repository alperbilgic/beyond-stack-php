<?php

declare(strict_types=1);

namespace App\Data;

final readonly class PlannedStep
{
    /**
     * Blank and invisible characters, as a regex character class: \s,
     * Unicode separators, control characters (NUL and the rest of what PHP's
     * trim() strips), zero-width characters and the BOM.
     */
    public const INSTRUCTION_BLANK = '[\s\p{Z}\p{Cc}\x{200B}-\x{200D}\x{2060}\x{FEFF}]';

    public function __construct(
        public string $outcomeKey,
        public string $skillLabel,
        public string $title,
        public string $exercise,
        public string $rationale,
        public int $estimatedMinutes,
        public string $completionCriterion,
        public ?int $goalRequirementId,
        public bool $isOptional = false,
        /** @var list<string> ordered micro-steps; [] for a legacy step */
        public array $instructions = [],
    ) {}

    /**
     * @return array{outcomeKey: string, skillLabel: string, title: string, exercise: string, rationale: string, estimatedMinutes: int, completionCriterion: string, goalRequirementId: ?int, isOptional: bool, instructions: list<string>}
     */
    public function toArray(): array
    {
        return [
            'outcomeKey' => $this->outcomeKey,
            'skillLabel' => $this->skillLabel,
            'title' => $this->title,
            'exercise' => $this->exercise,
            'rationale' => $this->rationale,
            'estimatedMinutes' => $this->estimatedMinutes,
            'completionCriterion' => $this->completionCriterion,
            'goalRequirementId' => $this->goalRequirementId,
            'isOptional' => $this->isOptional,
            'instructions' => $this->instructions,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['outcomeKey'],
            (string) $data['skillLabel'],
            (string) $data['title'],
            (string) $data['exercise'],
            (string) $data['rationale'],
            (int) $data['estimatedMinutes'],
            (string) $data['completionCriterion'],
            isset($data['goalRequirementId']) ? (int) $data['goalRequirementId'] : null,
            (bool) ($data['isOptional'] ?? false),
            self::instructionsFrom($data['instructions'] ?? []),
        );
    }

    /**
     * An instruction without leading or trailing blank characters of any
     * kind (INSTRUCTION_BLANK): Unicode spaces such as the non-breaking
     * space, control characters such as NUL, zero-width characters and the
     * byte order mark. The one trim rule for the
     * LLM response, the typed plan and the stored list. Invalid UTF-8 gives ''.
     */
    public static function trimInstruction(string $instruction): string
    {
        return preg_replace('/^'.self::INSTRUCTION_BLANK.'+|'.self::INSTRUCTION_BLANK.'+$/u', '', $instruction) ?? '';
    }

    /**
     * The string entries of a serialized list, in order; anything else is
     * dropped. Arrays without the key (stored before V2) give [].
     *
     * @return list<string>
     */
    private static function instructionsFrom(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, is_string(...)));
    }
}
