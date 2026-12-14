<?php

declare(strict_types=1);

namespace Tests\Unit\Enums;

use App\Enums\SkillLevel;
use PHPUnit\Framework\TestCase;

class SkillLevelTest extends TestCase
{
    public function test_levels_rank_and_meet(): void
    {
        $this->assertTrue(SkillLevel::WorkIndependently->meets(SkillLevel::FollowExample));
        $this->assertFalse(SkillLevel::Unknown->meets(SkillLevel::FollowExample));
        $this->assertTrue(SkillLevel::Unknown->meets(SkillLevel::Unknown));
        $this->assertSame('Can guide someone else', SkillLevel::GuideOthers->label());
    }

    public function test_ranks_are_ordered_from_zero_to_three(): void
    {
        $this->assertSame(0, SkillLevel::Unknown->rank());
        $this->assertSame(1, SkillLevel::FollowExample->rank());
        $this->assertSame(2, SkillLevel::WorkIndependently->rank());
        $this->assertSame(3, SkillLevel::GuideOthers->rank());
    }

    public function test_labels_and_values_match_the_contract(): void
    {
        $this->assertSame('Unknown', SkillLevel::Unknown->label());
        $this->assertSame('Can follow an example', SkillLevel::FollowExample->label());
        $this->assertSame('Can work independently', SkillLevel::WorkIndependently->label());
        $this->assertSame('work_independently', SkillLevel::WorkIndependently->value);
        $this->assertSame(SkillLevel::FollowExample, SkillLevel::from('follow_example'));
    }

    public function test_lower_level_does_not_meet_higher_requirement(): void
    {
        $this->assertFalse(SkillLevel::FollowExample->meets(SkillLevel::WorkIndependently));
        $this->assertTrue(SkillLevel::GuideOthers->meets(SkillLevel::GuideOthers));
    }
}
