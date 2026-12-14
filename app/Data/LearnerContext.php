<?php

declare(strict_types=1);

namespace App\Data;

final readonly class LearnerContext
{
    /**
     * @param  list<LearnerSkillSnapshot>  $skills
     */
    public function __construct(
        public int $learnerId,
        public string $displayName,
        public ?string $experienceSummary,
        public array $skills,
    ) {}

    /**
     * @return array{learnerId: int, displayName: string, experienceSummary: ?string, skills: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'learnerId' => $this->learnerId,
            'displayName' => $this->displayName,
            'experienceSummary' => $this->experienceSummary,
            'skills' => array_map(fn (LearnerSkillSnapshot $skill): array => $skill->toArray(), $this->skills),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<array<string, mixed>> $skills */
        $skills = $data['skills'] ?? [];

        return new self(
            (int) $data['learnerId'],
            (string) $data['displayName'],
            isset($data['experienceSummary']) ? (string) $data['experienceSummary'] : null,
            array_values(array_map(fn (array $skill): LearnerSkillSnapshot => LearnerSkillSnapshot::fromArray($skill), $skills)),
        );
    }
}
