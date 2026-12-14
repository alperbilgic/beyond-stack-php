<?php

declare(strict_types=1);

namespace App\Services\Budget;

/**
 * Display-time focus slice and missed-day continuity state for a learner's next step (D7).
 */
final readonly class DailyFocus
{
    public function __construct(
        public ?int $stepId,
        public int $part,
        public int $parts,
        public int $minutes,
        public bool $returningAfterGap,
        public int $daysAway,
    ) {}
}
