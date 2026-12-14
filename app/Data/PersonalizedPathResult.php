<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;

final readonly class PersonalizedPathResult
{
    /**
     * @param  list<PlannedStep>  $steps
     */
    public function __construct(
        public array $steps,
        public PathGenerationMode $mode,
        public ?LlmFailureReason $fallbackReason,
    ) {}

    /**
     * @return array{steps: list<array<string, mixed>>, mode: string, fallbackReason: ?string}
     */
    public function toArray(): array
    {
        return [
            'steps' => array_map(fn (PlannedStep $step): array => $step->toArray(), $this->steps),
            'mode' => $this->mode->value,
            'fallbackReason' => $this->fallbackReason?->value,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<array<string, mixed>> $steps */
        $steps = $data['steps'] ?? [];

        return new self(
            array_values(array_map(fn (array $step): PlannedStep => PlannedStep::fromArray($step), $steps)),
            PathGenerationMode::from((string) $data['mode']),
            isset($data['fallbackReason']) ? LlmFailureReason::from((string) $data['fallbackReason']) : null,
        );
    }
}
