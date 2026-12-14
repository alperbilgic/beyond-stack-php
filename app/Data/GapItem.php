<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\GapStatus;
use App\Enums\SkillLevel;

final readonly class GapItem
{
    public function __construct(
        public string $capabilityKey,
        public ?int $skillId,
        public ?string $customSkillName,
        public string $skillLabel,
        public SkillLevel $requiredLevel,
        public string $reason,
        public GapStatus $status,
        public ?string $evidence,
        public ?string $skipReason,
        public ?string $clarificationQuestion,
        public ?string $clarificationAnswer,
        public bool $isEssential,
        public ?int $requirementId,
        public bool $hasCatalogRelationships = true,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'capabilityKey' => $this->capabilityKey,
            'skillId' => $this->skillId,
            'customSkillName' => $this->customSkillName,
            'skillLabel' => $this->skillLabel,
            'requiredLevel' => $this->requiredLevel->value,
            'reason' => $this->reason,
            'status' => $this->status->value,
            'evidence' => $this->evidence,
            'skipReason' => $this->skipReason,
            'clarificationQuestion' => $this->clarificationQuestion,
            'clarificationAnswer' => $this->clarificationAnswer,
            'isEssential' => $this->isEssential,
            'requirementId' => $this->requirementId,
            'hasCatalogRelationships' => $this->hasCatalogRelationships,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['capabilityKey'],
            isset($data['skillId']) ? (int) $data['skillId'] : null,
            isset($data['customSkillName']) ? (string) $data['customSkillName'] : null,
            (string) $data['skillLabel'],
            SkillLevel::from((string) $data['requiredLevel']),
            (string) $data['reason'],
            GapStatus::from((string) $data['status']),
            isset($data['evidence']) ? (string) $data['evidence'] : null,
            isset($data['skipReason']) ? (string) $data['skipReason'] : null,
            isset($data['clarificationQuestion']) ? (string) $data['clarificationQuestion'] : null,
            isset($data['clarificationAnswer']) ? (string) $data['clarificationAnswer'] : null,
            (bool) $data['isEssential'],
            isset($data['requirementId']) ? (int) $data['requirementId'] : null,
            (bool) ($data['hasCatalogRelationships'] ?? true),
        );
    }
}
