<?php

declare(strict_types=1);

namespace App\Data;

final readonly class PathRevisionPreview
{
    /**
     * @param  list<PlannedStep>  $added
     * @param  list<int>  $removedStepIds
     * @param  list<RevisedStep>  $revised
     * @param  list<int>  $retainedCompletedStepIds
     */
    public function __construct(
        public int $learningPathId,
        public PersonalizedPathResult $candidate,
        public array $added,
        public array $removedStepIds,
        public array $revised,
        public array $retainedCompletedStepIds,
    ) {}

    /**
     * True when the revision adds, removes and revises nothing.
     */
    public function isEmpty(): bool
    {
        return $this->added === [] && $this->removedStepIds === [] && $this->revised === [];
    }

    /**
     * @return array{learningPathId: int, candidate: array<string, mixed>, added: list<array<string, mixed>>, removedStepIds: list<int>, revised: list<array<string, mixed>>, retainedCompletedStepIds: list<int>}
     */
    public function toArray(): array
    {
        return [
            'learningPathId' => $this->learningPathId,
            'candidate' => $this->candidate->toArray(),
            'added' => array_map(fn (PlannedStep $step): array => $step->toArray(), $this->added),
            'removedStepIds' => $this->removedStepIds,
            'revised' => array_map(fn (RevisedStep $step): array => $step->toArray(), $this->revised),
            'retainedCompletedStepIds' => $this->retainedCompletedStepIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<string, mixed> $candidate */
        $candidate = $data['candidate'];
        /** @var array<array<string, mixed>> $added */
        $added = $data['added'] ?? [];
        /** @var array<array<string, mixed>> $revised */
        $revised = $data['revised'] ?? [];

        return new self(
            (int) $data['learningPathId'],
            PersonalizedPathResult::fromArray($candidate),
            array_values(array_map(fn (array $step): PlannedStep => PlannedStep::fromArray($step), $added)),
            self::ids($data['removedStepIds'] ?? []),
            array_values(array_map(fn (array $step): RevisedStep => RevisedStep::fromArray($step), $revised)),
            self::ids($data['retainedCompletedStepIds'] ?? []),
        );
    }

    /**
     * @return list<int>
     */
    private static function ids(mixed $ids): array
    {
        return array_values(array_map(fn ($id): int => (int) $id, (array) $ids));
    }
}
