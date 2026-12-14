<?php

declare(strict_types=1);

namespace App\Services\Path;

use App\Data\ProgressSummary;
use App\Enums\GoalStatus;
use App\Enums\PathStatus;
use App\Enums\StepStatus;
use App\Models\LearningPath;
use App\Models\LearningStep;

/**
 * Tracks step completion and computes progress summaries for a learning path (D6).
 */
final class ProgressService
{
    /**
     * Marks a step complete idempotently. Completing the last required step
     * closes both the path and its goal.
     */
    public function complete(LearningStep $s): void
    {
        $s->getConnection()->transaction(function () use ($s): void {
            $s->refresh();

            if (self::stepStatus($s->status) === StepStatus::Completed) {
                return;
            }

            $s->update([
                'status' => StepStatus::Completed,
                'completed_at' => now(),
            ]);

            $path = $s->path()->firstOrFail();
            if (! $this->summary($path)->isComplete) {
                return;
            }

            if (self::pathStatus($path->status) !== PathStatus::Completed) {
                $path->update(['status' => PathStatus::Completed]);
            }

            $goal = $path->goal()->firstOrFail();
            if (self::goalStatus($goal->status) !== GoalStatus::Completed) {
                $goal->update(['status' => GoalStatus::Completed]);
            }
        });
    }

    /**
     * Computes completed step ids, the next actionable step, remaining
     * non-optional minutes, total minutes and whether the path is complete.
     */
    public function summary(LearningPath $p): ProgressSummary
    {
        $steps = $p->steps()->get();

        $completedStepIds = [];
        $firstPendingStepId = null;
        $remainingMinutes = 0;
        $totalMinutes = 0;
        $hasRequired = false;
        $hasPendingRequired = false;

        foreach ($steps as $step) {
            $totalMinutes += (int) $step->estimated_minutes;
            $status = self::stepStatus($step->status);
            $isOptional = (bool) $step->is_optional;

            if (! $isOptional) {
                $hasRequired = true;
            }

            if ($status === StepStatus::Completed) {
                $completedStepIds[] = (int) $step->id;
            } elseif ($status === StepStatus::Pending) {
                $firstPendingStepId ??= (int) $step->id;

                if (! $isOptional) {
                    $hasPendingRequired = true;
                    $remainingMinutes += (int) $step->estimated_minutes;
                }
            }
        }

        $isComplete = $steps->isNotEmpty() && ($hasRequired ? ! $hasPendingRequired : $firstPendingStepId === null);
        $nextStepId = $isComplete ? null : $firstPendingStepId;

        return new ProgressSummary(
            $completedStepIds,
            $nextStepId,
            $remainingMinutes,
            $totalMinutes,
            $isComplete,
        );
    }

    private static function stepStatus(mixed $value): StepStatus
    {
        return $value instanceof StepStatus ? $value : StepStatus::from((string) $value);
    }

    private static function pathStatus(mixed $value): PathStatus
    {
        return $value instanceof PathStatus ? $value : PathStatus::from((string) $value);
    }

    private static function goalStatus(mixed $value): GoalStatus
    {
        return $value instanceof GoalStatus ? $value : GoalStatus::from((string) $value);
    }
}
