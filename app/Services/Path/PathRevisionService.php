<?php

declare(strict_types=1);

namespace App\Services\Path;

use App\Data\PathRevisionPreview;
use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Data\RevisedStep;
use App\Enums\GoalStatus;
use App\Enums\PathStatus;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\LearningPath;
use App\Models\LearningStep;
use InvalidArgumentException;

/**
 * Compares a path with a candidate and applies the difference. Steps match
 * by outcome_key. Completed work is never deleted: a completed step whose
 * outcome still applies keeps its credit, and one whose outcome was dropped
 * stays completed at the end of the path, marked as no longer part of the
 * goal.
 */
final class PathRevisionService
{
    /** Leads the rationale of a completed step whose outcome left the goal. */
    public const NO_LONGER_PART = 'No longer part of this goal.';

    /** Tries of the applying transaction when another request holds the SQLite lock. */
    private const APPLY_ATTEMPTS = 3;

    public static function isNoLongerPartOfGoal(LearningStep $step): bool
    {
        return self::isCompleted($step) && str_starts_with($step->rationale, self::NO_LONGER_PART);
    }

    /**
     * What applying the candidate would change. Never writes.
     */
    public function preview(LearningPath $p, PersonalizedPathResult $candidate): PathRevisionPreview
    {
        [$matched, $leftovers] = $this->match($p, $candidate);

        $added = [];
        $revised = [];
        $retained = [];
        foreach ($candidate->steps as $index => $planned) {
            $step = $matched[$index];
            if ($step === null) {
                $added[] = $planned;
            } elseif (self::isCompleted($step)) {
                $retained[] = $step->id;
            } elseif ($this->differs($step, $planned)) {
                $revised[] = new RevisedStep($step->id, $planned);
            }
        }

        $removed = [];
        foreach ($leftovers as $step) {
            if (! self::isNoLongerPartOfGoal($step)) {
                $removed[] = $step->id;
            }
        }

        return new PathRevisionPreview($p->id, $candidate, $added, $removed, $revised, $retained);
    }

    /**
     * Brings the path in line with the preview's candidate, in one
     * transaction. The difference is computed again from the stored steps,
     * so a stale preview or a second apply changes nothing it should not.
     */
    public function apply(LearningPath $p, PathRevisionPreview $preview): LearningPath
    {
        if ($preview->learningPathId !== $p->id) {
            throw new InvalidArgumentException('The revision preview belongs to another learning path.');
        }

        /** @var LearningPath */
        return $p->getConnection()->transaction(
            fn (): LearningPath => $this->sync($p, $preview->candidate),
            self::APPLY_ATTEMPTS,
        );
    }

    private function sync(LearningPath $p, PersonalizedPathResult $candidate): LearningPath
    {
        $path = LearningPath::query()->findOrFail($p->id);
        [$matched, $leftovers] = $this->match($path, $candidate);

        /** @var list<LearningStep> $current */
        $current = [];
        foreach ($candidate->steps as $index => $planned) {
            $step = $matched[$index];
            if ($step === null) {
                $step = new LearningStep([
                    'learning_path_id' => $path->id,
                    'status' => StepStatus::Pending,
                    'completed_at' => null,
                ]);
                $this->fill($step, $planned);
            } elseif (self::isCompleted($step)) {
                $step->goal_requirement_id = $planned->goalRequirementId;
                if (self::isNoLongerPartOfGoal($step)) {
                    $step->rationale = ltrim(substr($step->rationale, strlen(self::NO_LONGER_PART)));
                }
            } else {
                $this->fill($step, $planned);
            }
            $current[] = $step;
        }

        $history = [];
        foreach ($leftovers as $step) {
            if (! self::isCompleted($step)) {
                $step->delete();

                continue;
            }
            if (! self::isNoLongerPartOfGoal($step)) {
                $step->rationale = self::NO_LONGER_PART.' '.$step->rationale;
            }
            $history[] = $step;
        }

        foreach ([...$current, ...$history] as $index => $step) {
            $step->sort_order = $index + 1;
            $step->save();
        }

        $total = 0;
        $requiredPending = false;
        foreach ($current as $step) {
            $total += $step->estimated_minutes;
            if (! self::isCompleted($step) && self::status($step) !== StepStatus::Skipped && ! $step->is_optional) {
                $requiredPending = true;
            }
        }

        $status = $requiredPending ? PathStatus::Active : PathStatus::Completed;
        $path->fill([
            'generation_mode' => $candidate->mode,
            'fallback_reason' => $candidate->fallbackReason?->value,
            'total_estimated_minutes' => $total,
            'status' => $status,
        ]);
        $path->save();

        $this->syncGoal($path, $status);

        return $path;
    }

    /**
     * A reopened path reopens its completed goal; a finished path finishes it.
     */
    private function syncGoal(LearningPath $path, PathStatus $status): void
    {
        $goal = Goal::query()->findOrFail($path->goal_id);

        if ($status === PathStatus::Completed) {
            $goal->fill(['status' => GoalStatus::Completed]);
        } elseif (self::goalStatus($goal->status) === GoalStatus::Completed) {
            $goal->fill(['status' => GoalStatus::Active]);
        }
        $goal->save();
    }

    /**
     * Pairs each candidate step with a stored step of the same outcome key,
     * preferring a completed one. Stored steps left unpaired are returned
     * second, in path order.
     *
     * @return array{array<int, ?LearningStep>, list<LearningStep>}
     */
    private function match(LearningPath $p, PersonalizedPathResult $candidate): array
    {
        $steps = $p->steps()->orderBy('id')->get()->all();
        usort($steps, fn (LearningStep $a, LearningStep $b): int => [self::isCompleted($a) ? 0 : 1, $a->sort_order, $a->id]
            <=> [self::isCompleted($b) ? 0 : 1, $b->sort_order, $b->id]);

        $byKey = [];
        foreach ($steps as $step) {
            $byKey[$step->outcome_key][] = $step;
        }

        $matched = [];
        $used = [];
        foreach ($candidate->steps as $index => $planned) {
            $step = isset($byKey[$planned->outcomeKey]) ? array_shift($byKey[$planned->outcomeKey]) : null;
            $matched[$index] = $step;
            if ($step !== null) {
                $used[$step->id] = true;
            }
        }

        $leftovers = array_values(array_filter($steps, fn (LearningStep $s): bool => ! isset($used[$s->id])));
        usort($leftovers, fn (LearningStep $a, LearningStep $b): int => [$a->sort_order, $a->id] <=> [$b->sort_order, $b->id]);

        return [$matched, $leftovers];
    }

    private function differs(LearningStep $step, PlannedStep $planned): bool
    {
        return $step->skill_label !== $planned->skillLabel
            || $step->title !== $planned->title
            || $step->exercise !== $planned->exercise
            || $step->rationale !== $planned->rationale
            || $step->estimated_minutes !== $planned->estimatedMinutes
            || $step->completion_criterion !== $planned->completionCriterion
            || (bool) $step->is_optional !== $planned->isOptional;
    }

    private function fill(LearningStep $step, PlannedStep $planned): void
    {
        $step->fill([
            'goal_requirement_id' => $planned->goalRequirementId,
            'outcome_key' => $planned->outcomeKey,
            'skill_label' => $planned->skillLabel,
            'title' => $planned->title,
            'exercise' => $planned->exercise,
            'rationale' => $planned->rationale,
            'estimated_minutes' => $planned->estimatedMinutes,
            'completion_criterion' => $planned->completionCriterion,
            'is_optional' => $planned->isOptional,
        ]);
    }

    private static function isCompleted(LearningStep $step): bool
    {
        return self::status($step) === StepStatus::Completed;
    }

    private static function status(LearningStep $step): StepStatus
    {
        return self::stepStatus($step->status);
    }

    /*
     * The models cast these columns to enums, but Larastan types them from
     * the migrations (string) because phpstan.neon does not enable
     * parseModelCastsMethod. These accept either form.
     */

    private static function stepStatus(mixed $value): StepStatus
    {
        return $value instanceof StepStatus ? $value : StepStatus::from((string) $value);
    }

    private static function goalStatus(mixed $value): GoalStatus
    {
        return $value instanceof GoalStatus ? $value : GoalStatus::from((string) $value);
    }
}
