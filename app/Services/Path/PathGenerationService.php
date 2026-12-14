<?php

declare(strict_types=1);

namespace App\Services\Path;

use App\Data\GapReport;
use App\Data\GoalContext;
use App\Data\LearnerContext;
use App\Data\LearnerSkillSnapshot;
use App\Data\PersonalizedPathResult;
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
     * A failed commit leaves Laravel's transaction level at zero but the
     * SQLite transaction open (Laravel rolls it back only when it retries
     * itself). Roll it back here, so that a retry can begin a new one and an
     * error leaves the connection clean. A caller's transaction is not ours
     * to roll back.
     */
    private function persistInTransaction(Connection $db, Goal $g, PersonalizedPathResult $candidate, bool $ownsTransaction): LearningPath
    {
        try {
            return $db->transaction(fn (): LearningPath => $this->persist($g, $candidate));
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

    private static function goalType(mixed $value): GoalType
    {
        return $value instanceof GoalType ? $value : GoalType::from((string) $value);
    }
}
