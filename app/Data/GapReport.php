<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\GapStatus;

final readonly class GapReport
{
    /**
     * @param  list<GapItem>  $items
     * @param  list<string>  $coverageEvidence
     */
    public function __construct(
        public int $goalId,
        public array $items,
        public bool $fullyCovered,
        public array $coverageEvidence,
    ) {}

    /**
     * Items the learner still has to work on: NeedsPractice or Uncertain.
     *
     * @return list<GapItem>
     */
    public function actionable(): array
    {
        return array_values(array_filter(
            $this->items,
            fn (GapItem $item): bool => in_array($item->status, [GapStatus::NeedsPractice, GapStatus::Uncertain], true),
        ));
    }

    /**
     * @return list<GapItem>
     */
    public function carried(): array
    {
        return array_values(array_filter(
            $this->items,
            fn (GapItem $item): bool => $item->status === GapStatus::CarriesOver,
        ));
    }

    public function byKey(string $capabilityKey): ?GapItem
    {
        foreach ($this->items as $item) {
            if ($item->capabilityKey === $capabilityKey) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Every capability key that is not excluded.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = [];
        foreach ($this->items as $item) {
            if ($item->status !== GapStatus::Excluded) {
                $keys[] = $item->capabilityKey;
            }
        }

        return $keys;
    }

    /**
     * @return array{goalId: int, items: list<array<string, mixed>>, fullyCovered: bool, coverageEvidence: list<string>}
     */
    public function toArray(): array
    {
        return [
            'goalId' => $this->goalId,
            'items' => array_map(fn (GapItem $item): array => $item->toArray(), $this->items),
            'fullyCovered' => $this->fullyCovered,
            'coverageEvidence' => $this->coverageEvidence,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<array<string, mixed>> $items */
        $items = $data['items'] ?? [];
        /** @var array<string> $evidence */
        $evidence = $data['coverageEvidence'] ?? [];

        return new self(
            (int) $data['goalId'],
            array_values(array_map(fn (array $item): GapItem => GapItem::fromArray($item), $items)),
            (bool) $data['fullyCovered'],
            array_values(array_map(fn ($line): string => (string) $line, $evidence)),
        );
    }
}
