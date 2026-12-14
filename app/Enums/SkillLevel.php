<?php

declare(strict_types=1);

namespace App\Enums;

enum SkillLevel: string
{
    case Unknown = 'unknown';
    case FollowExample = 'follow_example';
    case WorkIndependently = 'work_independently';
    case GuideOthers = 'guide_others';

    public function label(): string
    {
        return match ($this) {
            self::Unknown => 'Unknown',
            self::FollowExample => 'Can follow an example',
            self::WorkIndependently => 'Can work independently',
            self::GuideOthers => 'Can guide someone else',
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::Unknown => 0,
            self::FollowExample => 1,
            self::WorkIndependently => 2,
            self::GuideOthers => 3,
        };
    }

    /**
     * Unknown never meets a requirement above Unknown.
     */
    public function meets(SkillLevel $required): bool
    {
        return $this->rank() >= $required->rank();
    }
}
