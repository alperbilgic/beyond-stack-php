<?php

declare(strict_types=1);

namespace App\Data;

final readonly class PlannedStep
{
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
    ) {}

    /**
     * @return array{outcomeKey: string, skillLabel: string, title: string, exercise: string, rationale: string, estimatedMinutes: int, completionCriterion: string, goalRequirementId: ?int, isOptional: bool}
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
        );
    }
}
