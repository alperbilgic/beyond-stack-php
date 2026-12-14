<?php

declare(strict_types=1);

namespace App\Services\Capabilities;

use App\Enums\ExerciseVariant;
use App\Enums\SkillLevel;

/**
 * A requirement an outcome can decompose into. Its key is the stable
 * outcome key that gap items and learning steps carry.
 */
final readonly class Capability
{
    /**
     * @param  list<string>  $keywords  lower-case, matched whole-word against the outcome
     * @param  list<string>  $catalogSkillNames  skills.json names, resolved to ids by the gap service
     * @param  list<string>  $prerequisiteKeys
     * @param  array<string, ExerciseTemplate>  $exercises  keyed by ExerciseVariant->value
     */
    public function __construct(
        public string $key,
        public string $title,
        public array $keywords,
        public array $catalogSkillNames,
        public ?string $customSkillName,
        public SkillLevel $requiredLevel,
        public string $reason,
        public bool $essential,
        public array $prerequisiteKeys,
        public array $exercises,
    ) {}

    public function exercise(ExerciseVariant $variant): ?ExerciseTemplate
    {
        return $this->exercises[$variant->value] ?? null;
    }
}
