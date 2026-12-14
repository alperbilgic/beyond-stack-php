<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\SkillIntent;
use App\Enums\SkillLevel;

final readonly class CvDraftSkill
{
    public function __construct(
        public ?int $skillId,
        public string $name,
        public SkillLevel $suggestedLevel,
        public ?string $evidence,
        public SkillIntent $intent = SkillIntent::Known,
    ) {}

    /**
     * @return array{skillId: ?int, name: string, suggestedLevel: string, evidence: ?string, intent: string}
     */
    public function toArray(): array
    {
        return [
            'skillId' => $this->skillId,
            'name' => $this->name,
            'suggestedLevel' => $this->suggestedLevel->value,
            'evidence' => $this->evidence,
            'intent' => $this->intent->value,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            isset($data['skillId']) ? (int) $data['skillId'] : null,
            (string) $data['name'],
            SkillLevel::from((string) $data['suggestedLevel']),
            isset($data['evidence']) ? (string) $data['evidence'] : null,
            isset($data['intent']) ? SkillIntent::from((string) $data['intent']) : SkillIntent::Known,
        );
    }
}
