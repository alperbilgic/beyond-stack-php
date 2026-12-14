<?php

declare(strict_types=1);

namespace App\Enums;

enum PathGenerationMode: string
{
    case Personalized = 'personalized';
    case BasicFallback = 'basic_fallback';

    public function label(): string
    {
        return match ($this) {
            self::Personalized => 'Personalized path',
            self::BasicFallback => 'Basic path (LLM unavailable)',
        };
    }
}
