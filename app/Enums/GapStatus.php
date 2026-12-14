<?php

declare(strict_types=1);

namespace App\Enums;

enum GapStatus: string
{
    case CarriesOver = 'carries_over';
    case NeedsPractice = 'needs_practice';
    case Uncertain = 'uncertain';
    case Excluded = 'excluded';

    public function label(): string
    {
        return match ($this) {
            self::CarriesOver => 'Carries over',
            self::NeedsPractice => 'Needs practice',
            self::Uncertain => 'Uncertain',
            self::Excluded => 'Out of scope',
        };
    }
}
