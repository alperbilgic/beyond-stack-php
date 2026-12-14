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
use DomainException;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use Throwable;

/**
 * Compares a path with a candidate and applies the difference. Steps match
 * by outcome_key. Completed work is never deleted: a completed step whose
 * outcome still applies keeps its credit, and one whose outcome was dropped
 * stays completed as a history entry at the end of the path.
 *
 * A history entry is recorded in its sort_order, never in generated text:
 * it sits at HISTORY_SORT_BASE or above, a band that path generation (1..n)
 * never writes. Views label it with NO_LONGER_PART.
 */
final class PathRevisionService
{
    /** The label views show on a history entry (see isNoLongerPartOfGoal). */
    public const NO_LONGER_PART = 'No longer part of this goal.';

    /** First sort_order of the history band, after every step of the goal. */
    public const HISTORY_SORT_BASE = 100000;

    /** Tries of the applying transaction when another request holds the SQLite lock. */
    private const APPLY_ATTEMPTS = 3;

    /** Back-off before the next try, multiplied by the try number. */
    private const BACKOFF_MS = 50;

    public function __construct(
        private readonly ConcurrencyErrorDetector $concurrency,
    ) {}

    /**
     * True for a completed step whose outcome a revision dropped from the
     * goal: its credit is kept as history.
     */
    public static function isNoLongerPartOfGoal(LearningStep $step): bool
    {
        return self::isCompleted($step) && $step->sort_order >= self::HISTORY_SORT_BASE;
    }

    /**
     * What applying the candidate would change. Never writes.
     *
     * A step that only moves is listed as revised: a pending one with its
     * candidate text, a completed one with its stored text (its credit and
     * exercise stay as they are). A history entry the candidate brings back
     * is listed the same way.
     */
    public function preview(LearningPath $p, PersonalizedPathResult $candidate): PathRevisionPreview
    {
        [$matched, $leftovers] = $this->match($p, $candidate);
        $moved = $this->moved($matched);

        $added = [];
        $revised = [];
        $retained = [];
        foreach ($candidate->steps as $index => $planned) {
            $step = $matched[$index];
            if ($step === null) {
                $added[] = $planned;
            } elseif (self::isCompleted($step)) {
                $retained[] = $step->id;
                if (isset($moved[$step->id]) || self::isNoLongerPartOfGoal($step)) {
                    $revised[] = new RevisedStep($step->id, self::stored($step));
                }
            } elseif (isset($moved[$step->id]) || $this->differs($step, $planned)) {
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
     *
     * A blocked commit is retried after a short back-off when this service
     * owns the transaction; inside a caller's transaction the error is left
     * to the caller.
     *
     * @throws DomainException when a newer path of the goal supersedes this one
     */
    public function apply(LearningPath $p, PathRevisionPreview $preview): LearningPath
    {
        if ($preview->learningPathId !== $p->id) {
            throw new InvalidArgumentException('The revision preview belongs to another learning path.');
        }

        $db = $p->getConnection();
        $ownsTransaction = $db->transactionLevel() === 0;

        /** @var LearningPath */
        return retry(
            $ownsTransaction ? self::APPLY_ATTEMPTS : 1,
            fn (): LearningPath => $this->applyInTransaction($db, $p, $preview->candidate, $ownsTransaction),
            fn (int $attempt): int => self::BACKOFF_MS * $attempt,
            fn (Throwable $e): bool => $this->concurrency->causedByConcurrencyError($e),
        );
    }

    /**
     * A failed commit leaves Laravel's transaction level at zero but the
     * SQLite transaction open. Roll it back here, so that a retry can begin
     * a new one and an error leaves the connection clean. A caller's
     * transaction is not ours to roll back.
     */
    private function applyInTransaction(Connection $db, LearningPath $p, PersonalizedPathResult $candidate, bool $ownsTransaction): LearningPath
    {
        try {
            return $db->transaction(fn (): LearningPath => $this->sync($p, $candidate));
        } catch (Throwable $e) {
            if ($ownsTransaction && $db->transactionLevel() === 0) {
                $pdo = $db->getPdo();
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }

            throw $e;
        }
    }

    private function sync(LearningPath $p, PersonalizedPathResult $candidate): LearningPath
    {
        $path = LearningPath::query()->findOrFail($p->id);
        if (LearningPath::query()->where('goal_id', $path->goal_id)->where('id', '>', $path->id)->exists()) {
            throw new DomainException('A newer learning path has replaced this one; revise the newer path.');
        }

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
            } else {
                $this->fill($step, $planned);
            }
            $current[] = $step;
        }

        $history = [];
        foreach ($leftovers as $step) {
            if (self::isCompleted($step)) {
                $history[] = $step;
            } else {
                $step->delete();
            }
        }

        foreach ($current as $index => $step) {
            $step->sort_order = $index + 1;
            $step->save();
        }
        foreach ($history as $index => $step) {
            $step->sort_order = self::HISTORY_SORT_BASE + $index;
            $step->save();
        }

        $total = 0;
        $requiredPending = false;
        foreach ($current as $step) {
            $total += $step->estimated_minutes;
            if (self::status($step) === StepStatus::Pending && ! $step->is_optional) {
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
     * Ids of the stored steps whose order relative to the other kept steps
     * changes. Added steps and history entries do not count as moves.
     *
     * @param  array<int, ?LearningStep>  $matched
     * @return array<int, true>
     */
    private function moved(array $matched): array
    {
        $kept = array_values(array_filter($matched, fn (?LearningStep $s): bool => $s !== null && ! self::isNoLongerPartOfGoal($s)));
        $stored = $kept;
        usort($stored, fn (LearningStep $a, LearningStep $b): int => [$a->sort_order, $a->id] <=> [$b->sort_order, $b->id]);

        $moved = [];
        foreach ($kept as $index => $step) {
            if ($stored[$index]->id !== $step->id) {
                $moved[$step->id] = true;
            }
        }

        return $moved;
    }

    /**
     * A stored step as a planned step, for a revision that keeps its text.
     */
    private static function stored(LearningStep $step): PlannedStep
    {
        return new PlannedStep(
            $step->outcome_key,
            $step->skill_label,
            $step->title,
            $step->exercise,
            $step->rationale,
            $step->estimated_minutes,
            $step->completion_criterion,
            $step->goal_requirement_id,
            (bool) $step->is_optional,
            $step->instructionList(),
        );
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
            || (bool) $step->is_optional !== $planned->isOptional
            || self::instructionsDiffer($step, $planned);
    }

    /**
     * Compares normalized lists, so a legacy null and [] are equal.
     */
    public static function instructionsDiffer(LearningStep $step, PlannedStep $planned): bool
    {
        return $step->instructionList() !== LearningStep::normalizeInstructions($planned->instructions);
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
            'instructions' => LearningStep::normalizeInstructions($planned->instructions),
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
