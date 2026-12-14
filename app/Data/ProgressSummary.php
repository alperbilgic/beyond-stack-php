<?php

declare(strict_types=1);

namespace App\Data;

final readonly class ProgressSummary
{
    /**
     * @param  list<int>  $completedStepIds
     */
    public function __construct(
        public array $completedStepIds,
        public ?int $nextStepId,
        public int $remainingMinutes,
        public int $totalMinutes,
        public bool $isComplete,
    ) {}

    /**
     * @return array{completedStepIds: list<int>, nextStepId: ?int, remainingMinutes: int, totalMinutes: int, isComplete: bool}
     */
    public function toArray(): array
    {
        return [
            'completedStepIds' => $this->completedStepIds,
            'nextStepId' => $this->nextStepId,
            'remainingMinutes' => $this->remainingMinutes,
            'totalMinutes' => $this->totalMinutes,
            'isComplete' => $this->isComplete,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<int|string> $completed */
        $completed = $data['completedStepIds'] ?? [];

        return new self(
            array_values(array_map(fn ($id): int => (int) $id, $completed)),
            isset($data['nextStepId']) ? (int) $data['nextStepId'] : null,
            (int) $data['remainingMinutes'],
            (int) $data['totalMinutes'],
            (bool) $data['isComplete'],
        );
    }
}
