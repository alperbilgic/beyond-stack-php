<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\GoalType;

final readonly class GoalContext
{
    public function __construct(
        public int $goalId,
        public string $rawInput,
        public string $agreedOutcome,
        public GoalType $goalType,
        public ?string $scopeNotes,
    ) {}

    /**
     * @return array{goalId: int, rawInput: string, agreedOutcome: string, goalType: string, scopeNotes: ?string}
     */
    public function toArray(): array
    {
        return [
            'goalId' => $this->goalId,
            'rawInput' => $this->rawInput,
            'agreedOutcome' => $this->agreedOutcome,
            'goalType' => $this->goalType->value,
            'scopeNotes' => $this->scopeNotes,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) $data['goalId'],
            (string) $data['rawInput'],
            (string) $data['agreedOutcome'],
            GoalType::from((string) $data['goalType']),
            isset($data['scopeNotes']) ? (string) $data['scopeNotes'] : null,
        );
    }
}
