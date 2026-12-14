<?php

declare(strict_types=1);

namespace Tests\Unit\Data;

use App\Data\GapItem;
use App\Data\GapReport;
use App\Enums\GapStatus;
use App\Enums\SkillLevel;
use PHPUnit\Framework\TestCase;

class GapReportTest extends TestCase
{
    public function test_actionable_and_keys_skip_carried_and_excluded(): void
    {
        $report = $this->report();

        $this->assertSame(['b', 'c'], array_map(fn ($i) => $i->capabilityKey, $report->actionable()));
        $this->assertSame(['a', 'b', 'c'], $report->keys());
        $this->assertNull($report->byKey('zzz'));
    }

    public function test_carried_and_by_key(): void
    {
        $report = $this->report();

        $this->assertSame(['a'], array_map(fn ($i) => $i->capabilityKey, $report->carried()));
        $this->assertSame(GapStatus::Excluded, $report->byKey('d')?->status);
        $this->assertSame('b', $report->byKey('b')?->capabilityKey);
    }

    private function report(): GapReport
    {
        return new GapReport(7, [
            $this->item('a', GapStatus::CarriesOver),
            $this->item('b', GapStatus::NeedsPractice),
            $this->item('c', GapStatus::Uncertain),
            $this->item('d', GapStatus::Excluded),
        ], false, []);
    }

    private function item(string $key, GapStatus $status): GapItem
    {
        return new GapItem(
            capabilityKey: $key,
            skillId: null,
            customSkillName: null,
            skillLabel: 'Skill '.$key,
            requiredLevel: SkillLevel::FollowExample,
            reason: 'Reason '.$key,
            status: $status,
            evidence: null,
            skipReason: null,
            clarificationQuestion: null,
            clarificationAnswer: null,
            isEssential: true,
            requirementId: null,
        );
    }
}
