<?php

declare(strict_types=1);

namespace App\Services\Gap;

use App\Data\GapReport;

final readonly class ExclusionResult
{
    public function __construct(
        public GapReport $report,
        public bool $wasEssential,
        public ?string $affectedOutcomePart,
    ) {}
}
