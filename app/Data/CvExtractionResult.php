<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\LlmFailureReason;

final readonly class CvExtractionResult
{
    /**
     * @param  list<CvDraftSkill>  $skills
     * @param  list<string>  $experienceNotes
     */
    public function __construct(
        public array $skills,
        public array $experienceNotes,
        public bool $usedFallback,
        public ?LlmFailureReason $fallbackReason,
    ) {}

    /**
     * @return array{skills: list<array<string, mixed>>, experienceNotes: list<string>, usedFallback: bool, fallbackReason: ?string}
     */
    public function toArray(): array
    {
        return [
            'skills' => array_map(fn (CvDraftSkill $skill): array => $skill->toArray(), $this->skills),
            'experienceNotes' => $this->experienceNotes,
            'usedFallback' => $this->usedFallback,
            'fallbackReason' => $this->fallbackReason?->value,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<array<string, mixed>> $skills */
        $skills = $data['skills'] ?? [];
        /** @var array<string> $notes */
        $notes = $data['experienceNotes'] ?? [];

        return new self(
            array_values(array_map(fn (array $skill): CvDraftSkill => CvDraftSkill::fromArray($skill), $skills)),
            array_values(array_map(fn ($note): string => (string) $note, $notes)),
            (bool) $data['usedFallback'],
            isset($data['fallbackReason']) ? LlmFailureReason::from((string) $data['fallbackReason']) : null,
        );
    }
}
