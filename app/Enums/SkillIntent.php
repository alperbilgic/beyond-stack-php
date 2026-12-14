<?php

declare(strict_types=1);

namespace App\Enums;

enum SkillIntent: string
{
    case Known = 'known';
    case Target = 'target';

    public function label(): string
    {
        return match ($this) {
            self::Known => 'I know this',
            self::Target => 'I want to learn this',
        };
    }
}
