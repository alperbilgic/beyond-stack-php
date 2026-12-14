<?php

declare(strict_types=1);

namespace App\Services\Path;

use App\Data\GapReport;
use App\Data\GoalContext;
use App\Data\LearnerContext;
use App\Data\LearnerSkillSnapshot;
use App\Data\PersonalizedPathResult;
use App\Enums\GoalStatus;
use App\Enums\GoalType;
use App\Enums\PathGenerationMode;
use App\Enums\PathStatus;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\LearnerSkill;
use App\Models\LearningPath;
use App\Services\Llm\LlmClientInterface;
use App\Services\Llm\LlmUnavailableException;
use Closure;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Turns a confirmed gap into a learning path: the LLM first, then strict
 * validation, then the basic path on any failure, then persistence.
 */
final class PathGenerationService
{
    /** Tries of the persisting transaction when another request holds the SQLite lock. */
    private const PERSIST_ATTEMPTS = 5;

    /** Back-off before the next try, multiplied by the try number. */
    private const BACKOFF_MS = 50;

    /** Generations of one build before it gives up on a gap that keeps changing. */
    private const BUILD_ROUNDS = 2;

    /** The guarded build transaction found the goal completed. */
    private const GOAL_COMPLETED = 'goal_completed';

    /** The guarded build transaction found the goal or its gap changed since generation. */
    private const GAP_CHANGED = 'gap_changed';

    public function __construct(
        private readonly LlmClientInterface $llm,
        private readonly BasicPathGenerator $basic,
        private readonly PlannedStepValidator $validator,
        private readonly ConcurrencyErrorDetector $concurrency,
    ) {}

    /**
     * The path the goal would get now. Never persists anything.
     */
    public function candidate(Goal $g, GapReport $gap): PersonalizedPathResult
    {
        $learner = $this->learnerContext($g);
        $goal = $this->goalContext($g);

        try {
            $result = $this->llm->personalizePath($learner, $goal, $gap);
            $this->validator->validate($result, $gap);

            return new PersonalizedPathResult($result->steps, PathGenerationMode::Personalized, null);
        } catch (LlmUnavailableException $e) {
            return $this->basic->generate($gap, $goal, $learner, $e->reason);
        }
    }

    /**
     * Persists the goal's path in one transaction. A goal has one active
     * path: when it exists, it is returned unchanged.
     *
     * Two overlapping requests can both read "no active path" in their
     * deferred SQLite transactions; the one that writes second then fails on
     * the lock, while writing or while committing. That whole transaction is
     * retried after a short back-off, so its next read sees the path the
     * other request committed and returns it. Inside an outer transaction a
     * retry cannot see that commit: the caller owns that transaction and its
     * retries, so the error is left to it.
     */
    public function generate(Goal $g, GapReport $gap): LearningPath
    {
        $existing = $g->activePath();
        if ($existing !== null) {
            return $existing;
        }

        $candidate = $this->candidate($g, $gap);
        $db = $g->getConnection();
        $ownsTransaction = $db->transactionLevel() === 0;

        /** @var LearningPath */
        return retry(
            $ownsTransaction ? self::PERSIST_ATTEMPTS : 1,
            fn (): LearningPath => $this->persistInTransaction($db, $g, $candidate, $ownsTransaction),
            fn (int $attempt): int => self::BACKOFF_MS * $attempt,
            fn (Throwable $e): bool => $this->concurrency->causedByConcurrencyError($e),
        );
    }

    /**
     * Builds the goal's path for Build my path. An active path is returned
     * unchanged, and a draft goal that has one is activated. Otherwise the
     * candidate (LLM, then the basic fallback) is generated with no
     * transaction open, because the LLM call can take seconds. One short
     * transaction then re-reads the goal: a completed goal gets nothing,
     * and a goal or gap that changed since the candidate was generated is
     * not persisted from it. Otherwise it persists the path and activates a
     * draft goal. A changed gap is read again and generated from once more.
     *
     * @param  Closure(Goal): GapReport  $currentGap  derives the goal's gap from its current outcome
     *                                                and profile (it may persist the derived
     *                                                requirements); called inside the short
     *                                                transaction and before a regeneration
     * @return LearningPath|null null when the goal is completed or its gap kept changing
     */
    public function build(Goal $g, GapReport $gap, Closure $currentGap): ?LearningPath
    {
        $existing = $g->activePath();
        if ($existing !== null) {
            $this->activateDraft($g);

            return $existing;
        }

        $db = $g->getConnection();
        $ownsTransaction = $db->transactionLevel() === 0;
        $goal = $g;

        $rounds = 0;
        while (true) {
            $rounds++;
            if (self::goalStatus($goal->status) === GoalStatus::Completed) {
                return null;
            }

            $context = $this->goalContext($goal);
            $candidate = $this->candidate($goal, $gap);

            /** @var LearningPath|string $result */
            $result = retry(
                $ownsTransaction ? self::PERSIST_ATTEMPTS : 1,
                fn (): LearningPath|string => $this->inTransaction(
                    $db,
                    $ownsTransaction,
                    fn (): LearningPath|string => $this->persistIfCurrent($goal, $gap, $context, $candidate, $currentGap),
                ),
                fn (int $attempt): int => self::BACKOFF_MS * $attempt,
                fn (Throwable $e): bool => $this->concurrency->causedByConcurrencyError($e),
            );

            if ($result instanceof LearningPath) {
                return $result;
            }

            if ($result === self::GOAL_COMPLETED) {
                return null;
            }

            if ($rounds >= self::BUILD_ROUNDS) {
                return null;
            }

            // Deriving the gap writes requirements, so it gets the same
            // contention retry as the guarded transaction.
            $goal = $goal->fresh() ?? $goal;
            $fresh = $goal;
            /** @var GapReport $gap */
            $gap = retry(
                $ownsTransaction ? self::PERSIST_ATTEMPTS : 1,
                fn (): GapReport => $this->inTransaction($db, $ownsTransaction, fn (): GapReport => $currentGap($fresh)),
                fn (int $attempt): int => self::BACKOFF_MS * $attempt,
                fn (Throwable $e): bool => $this->concurrency->causedByConcurrencyError($e),
            );
        }
    }

    /**
     * Runs inside the build transaction: persists the candidate only while
     * the goal and its gap are still what it was generated from.
     *
     * @param  Closure(Goal): GapReport  $currentGap
     */
    private function persistIfCurrent(Goal $g, GapReport $gap, GoalContext $context, PersonalizedPathResult $candidate, Closure $currentGap): LearningPath|string
    {
        $goal = Goal::query()->whereKey($g->id)->firstOrFail();
        if (self::goalStatus($goal->status) === GoalStatus::Completed) {
            return self::GOAL_COMPLETED;
        }

        $active = $goal->activePath();
        if ($active !== null) {
            $this->activateDraft($goal);

            return $active;
        }

        if ($this->goalContext($goal)->toArray() !== $context->toArray()
            || $currentGap($goal)->toArray() !== $gap->toArray()) {
            return self::GAP_CHANGED;
        }

        $path = $this->persist($goal, $candidate);
        $this->activateDraft($goal);

        return $path;
    }

    /**
     * Only a draft becomes active, so a goal completed meanwhile stays completed.
     */
    private function activateDraft(Goal $goal): void
    {
        Goal::query()->whereKey($goal->id)
            ->where('status', GoalStatus::Draft->value)
            ->update(['status' => GoalStatus::Active->value]);
    }

    /**
     * A failed commit leaves Laravel's transaction level at zero but the
     * SQLite transaction open (Laravel rolls it back only when it retries
     * itself). Roll it back here, so that a retry can begin a new one and an
     * error leaves the connection clean. A caller's transaction is not ours
     * to roll back.
     */
    private function persistInTransaction(Connection $db, Goal $g, PersonalizedPathResult $candidate, bool $ownsTransaction): LearningPath
    {
        return $this->inTransaction($db, $ownsTransaction, fn (): LearningPath => $this->persist($g, $candidate));
    }

    /**
     * Runs the work in one transaction, cleaning up after a failed commit as
     * described on persistInTransaction().
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function inTransaction(Connection $db, bool $ownsTransaction, Closure $work): mixed
    {
        try {
            return $db->transaction($work);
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

    /**
     * Runs inside the transaction: reads the active path again, else writes
     * the candidate.
     */
    private function persist(Goal $g, PersonalizedPathResult $candidate): LearningPath
    {
        $existing = $g->activePath();
        if ($existing !== null) {
            return $existing;
        }

        $total = 0;
        foreach ($candidate->steps as $step) {
            $total += $step->estimatedMinutes;
        }

        $path = $g->paths()->create([
            'generation_mode' => $candidate->mode,
            'fallback_reason' => $candidate->fallbackReason?->value,
            'total_estimated_minutes' => $total,
            'status' => PathStatus::Active,
        ]);

        foreach ($candidate->steps as $index => $step) {
            $path->steps()->create([
                'goal_requirement_id' => $step->goalRequirementId,
                'outcome_key' => $step->outcomeKey,
                'skill_label' => $step->skillLabel,
                'title' => $step->title,
                'exercise' => $step->exercise,
                'rationale' => $step->rationale,
                'estimated_minutes' => $step->estimatedMinutes,
                'completion_criterion' => $step->completionCriterion,
                'instructions' => $step->instructions,
                'status' => StepStatus::Pending,
                'sort_order' => $index + 1,
                'completed_at' => null,
                'is_optional' => $step->isOptional,
            ]);
        }

        return $path;
    }

    private function learnerContext(Goal $g): LearnerContext
    {
        $learner = $g->learner()->firstOrFail();
        $skills = $learner->skills()->with('skill')->orderBy('id')->get()
            ->map(fn (LearnerSkill $s): LearnerSkillSnapshot => new LearnerSkillSnapshot(
                $s->skill_id,
                $s->label(),
                self::level($s->level),
                self::intent($s->intent),
                $s->evidence_note,
            ))
            ->values()
            ->all();

        return new LearnerContext($learner->id, $learner->display_name, $learner->experience_summary, $skills);
    }

    private function goalContext(Goal $g): GoalContext
    {
        return new GoalContext(
            $g->id,
            $g->raw_input,
            $g->agreed_outcome ?? $g->raw_input,
            self::goalType($g->goal_type),
            $g->scope_notes,
        );
    }

    /*
     * The models cast these columns to enums, but Larastan types them from
     * the migrations (string) because phpstan.neon does not enable
     * parseModelCastsMethod. These accept either form.
     */

    private static function level(mixed $value): SkillLevel
    {
        return $value instanceof SkillLevel ? $value : SkillLevel::from((string) $value);
    }

    private static function intent(mixed $value): SkillIntent
    {
        return $value instanceof SkillIntent ? $value : SkillIntent::from((string) $value);
    }

    private static function goalStatus(mixed $value): GoalStatus
    {
        return $value instanceof GoalStatus ? $value : GoalStatus::from((string) $value);
    }

    private static function goalType(mixed $value): GoalType
    {
        return $value instanceof GoalType ? $value : GoalType::from((string) $value);
    }
}
