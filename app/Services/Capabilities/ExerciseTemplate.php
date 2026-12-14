<?php

declare(strict_types=1);

namespace App\Services\Capabilities;

use App\Enums\ExerciseVariant;

/**
 * One exercise variant of a capability. The rationale may contain the
 * placeholders {evidence} and {skill}, which the path generator fills in.
 */
final readonly class ExerciseTemplate
{
    public function __construct(
        public ExerciseVariant $variant,
        public string $title,
        public string $exercise,
        public string $completionCriterion,
        public int $minutes,
        public string $rationale,
    ) {}
}
