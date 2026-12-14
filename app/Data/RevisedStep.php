<?php

declare(strict_types=1);

namespace App\Data;

final readonly class RevisedStep
{
    public function __construct(
        public int $stepId,
        public PlannedStep $replacement,
    ) {}

    /**
     * @return array{stepId: int, replacement: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'stepId' => $this->stepId,
            'replacement' => $this->replacement->toArray(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<string, mixed> $replacement */
        $replacement = $data['replacement'];

        return new self(
            (int) $data['stepId'],
            PlannedStep::fromArray($replacement),
        );
    }
}
