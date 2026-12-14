<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\SkillIntent;
use App\Enums\SkillLevel;

final readonly class LearnerSkillSnapshot
{
    public function __construct(
        public ?int $skillId,
        public string $skillLabel,
        public SkillLevel $level,
        public SkillIntent $intent,
        public ?string $evidence,
    ) {}

    /**
     * @return array{skillId: ?int, skillLabel: string, level: string, intent: string, evidence: ?string}
     */
    public function toArray(): array
    {
        return [
            'skillId' => $this->skillId,
            'skillLabel' => $this->skillLabel,
            'level' => $this->level->value,
            'intent' => $this->intent->value,
            'evidence' => $this->evidence,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            isset($data['skillId']) ? (int) $data['skillId'] : null,
            (string) $data['skillLabel'],
            SkillLevel::from((string) $data['level']),
            SkillIntent::from((string) $data['intent']),
            isset($data['evidence']) ? (string) $data['evidence'] : null,
        );
    }
}
