<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\GoalType;
use App\Enums\InterpretationMode;
use App\Enums\LlmFailureReason;

final readonly class GoalInterpretationResult
{
    /**
     * @param  list<int>  $targetSkillIds
     */
    public function __construct(
        public string $rawGoal,
        public ?string $suggestedOutcome,
        public GoalType $goalType,
        public array $targetSkillIds,
        public bool $isConcrete,
        public ?string $scopeNotes,
        public InterpretationMode $mode,
        public ?LlmFailureReason $fallbackReason,
    ) {}

    /**
     * @return array{rawGoal: string, suggestedOutcome: ?string, goalType: string, targetSkillIds: list<int>, isConcrete: bool, scopeNotes: ?string, mode: string, fallbackReason: ?string}
     */
    public function toArray(): array
    {
        return [
            'rawGoal' => $this->rawGoal,
            'suggestedOutcome' => $this->suggestedOutcome,
            'goalType' => $this->goalType->value,
            'targetSkillIds' => $this->targetSkillIds,
            'isConcrete' => $this->isConcrete,
            'scopeNotes' => $this->scopeNotes,
            'mode' => $this->mode->value,
            'fallbackReason' => $this->fallbackReason?->value,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<int|string> $ids */
        $ids = $data['targetSkillIds'] ?? [];

        return new self(
            (string) $data['rawGoal'],
            isset($data['suggestedOutcome']) ? (string) $data['suggestedOutcome'] : null,
            GoalType::from((string) $data['goalType']),
            array_values(array_map(fn ($id): int => (int) $id, $ids)),
            (bool) $data['isConcrete'],
            isset($data['scopeNotes']) ? (string) $data['scopeNotes'] : null,
            InterpretationMode::from((string) $data['mode']),
            isset($data['fallbackReason']) ? LlmFailureReason::from((string) $data['fallbackReason']) : null,
        );
    }
}
