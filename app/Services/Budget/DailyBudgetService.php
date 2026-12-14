<?php

declare(strict_types=1);

namespace App\Services\Budget;

use App\Models\Learner;
use App\Models\LearningPath;
use App\Models\LearningStep;
use App\Services\Path\ProgressService;
use Carbon\CarbonImmutable;

/**
 * Computes display-time daily focus slices and missed-day continuity without altering path progress (D7).
 */
final class DailyBudgetService
{
    public function __construct(
        private readonly ProgressService $progress,
    ) {}

    /**
     * Computes today's focus for the learner's next current step and whether they are returning after a missed day.
     */
    public function focusFor(Learner $l, LearningPath $p, CarbonImmutable $today): DailyFocus
    {
        $daysAway = $this->daysAway($l, $today);
        $returningAfterGap = $daysAway > 1;

        $summary = $this->progress->summary($p);
        $currentSteps = $this->progress->currentSteps($p);
        $nextStep = $summary->nextStepId !== null
            ? $currentSteps->firstWhere('id', $summary->nextStepId)
            : null;

        if (! $nextStep instanceof LearningStep) {
            return new DailyFocus(
                stepId: null,
                part: 0,
                parts: 0,
                minutes: 0,
                returningAfterGap: $returningAfterGap,
                daysAway: $daysAway,
            );
        }

        $stepMinutes = max(0, (int) $nextStep->estimated_minutes);
        $budget = $l->daily_budget_minutes;

        if ($budget === null || $budget <= 0 || $stepMinutes <= $budget) {
            return new DailyFocus(
                stepId: (int) $nextStep->id,
                part: 1,
                parts: 1,
                minutes: $stepMinutes,
                returningAfterGap: $returningAfterGap,
                daysAway: $daysAway,
            );
        }

        return new DailyFocus(
            stepId: (int) $nextStep->id,
            part: 1,
            parts: (int) ceil($stepMinutes / $budget),
            minutes: $budget,
            returningAfterGap: $returningAfterGap,
            daysAway: $daysAway,
        );
    }

    /**
     * Records learner activity for the given calendar day.
     */
    public function touch(Learner $l, CarbonImmutable $today): void
    {
        $todayDate = $today->toDateString();

        if ($l->last_active_on !== null && $l->last_active_on->toDateString() === $todayDate) {
            return;
        }

        $l->update([
            'last_active_on' => $todayDate,
        ]);
    }

    /**
     * Saves or clears the learner's optional daily time budget.
     */
    public function updateBudget(Learner $l, ?int $dailyBudgetMinutes): void
    {
        $l->update([
            'daily_budget_minutes' => $dailyBudgetMinutes,
        ]);
    }

    private function daysAway(Learner $learner, CarbonImmutable $today): int
    {
        $lastActive = $learner->last_active_on;
        if ($lastActive === null) {
            return 0;
        }

        $lastDate = CarbonImmutable::parse($lastActive->toDateString(), 'UTC');
        $todayDate = CarbonImmutable::parse($today->toDateString(), 'UTC');

        return max(0, (int) $lastDate->diffInDays($todayDate));
    }
}
