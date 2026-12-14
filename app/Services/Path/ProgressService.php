<?php

declare(strict_types=1);

namespace App\Services\Path;

use App\Data\ProgressSummary;
use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Enums\PathStatus;
use App\Enums\SkillIntent;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\LearningPath;
use App\Models\LearningStep;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Tracks step completion, progress summaries and carried-over evidence for a learning path (D6).
 */
final class ProgressService
{
    /** Tries of the completion transaction when another request holds the SQLite lock. */
    private const COMPLETE_ATTEMPTS = 5;

    /** Back-off before the next try, multiplied by the try number. */
    private const BACKOFF_MS = 50;

    private const NEUTRAL_CARRIED_EVIDENCE = 'Covered by your existing skill profile.';

    public function __construct(
        private readonly ConcurrencyErrorDetector $concurrency,
    ) {}

    /**
     * Marks a step complete idempotently. Completing the last required step
     * closes both the path and its goal. Retries briefly on SQLite lock
     * contention when not inside a caller-owned transaction.
     */
    public function complete(LearningStep $s): void
    {
        $db = $s->getConnection();
        $ownsTransaction = $db->transactionLevel() === 0;

        retry(
            $ownsTransaction ? self::COMPLETE_ATTEMPTS : 1,
            fn () => $this->completeInTransaction($db, $s, $ownsTransaction),
            fn (int $attempt): int => self::BACKOFF_MS * $attempt,
            fn (Throwable $e): bool => $this->concurrency->causedByConcurrencyError($e),
        );
    }

    /**
     * Computes completed step ids, the next actionable step, remaining
     * non-optional minutes, total minutes and whether the path is complete.
     * A completed step a revision dropped from the goal (a history entry)
     * keeps its credit but is not part of the path's progress.
     */
    public function summary(LearningPath $p): ProgressSummary
    {
        return $this->summarizeSteps($this->currentSteps($p));
    }

    /**
     * The path's steps in order, without the history entries a revision
     * left for credit (see PathRevisionService::isNoLongerPartOfGoal).
     *
     * @return Collection<int, LearningStep>
     */
    public function currentSteps(LearningPath $p): Collection
    {
        return $p->steps()->get()
            ->reject(fn (LearningStep $step): bool => PathRevisionService::isNoLongerPartOfGoal($step))
            ->values();
    }

    /**
     * Completed steps a revision dropped from the goal, kept as history.
     *
     * @return Collection<int, LearningStep>
     */
    public function historySteps(LearningPath $p): Collection
    {
        return $p->steps()->get()
            ->filter(fn (LearningStep $step): bool => PathRevisionService::isNoLongerPartOfGoal($step))
            ->values();
    }

    /**
     * Completion percentage (0-100) using the same required/optional rules as summary().
     */
    public function progressPercent(LearningPath $p): int
    {
        $steps = $this->currentSteps($p);
        $summary = $this->summarizeSteps($steps);

        if ($summary->isComplete) {
            return 100;
        }

        $required = $steps->filter(fn (LearningStep $step): bool => ! (bool) $step->is_optional);
        if ($required->isNotEmpty()) {
            $doneRequired = $required
                ->filter(fn (LearningStep $step): bool => self::stepStatus($step->status) !== StepStatus::Pending)
                ->count();

            return (int) round(($doneRequired / $required->count()) * 100);
        }

        if ($steps->isEmpty()) {
            return 0;
        }

        return (int) round((count($summary->completedStepIds) / $steps->count()) * 100);
    }

    /**
     * Returns carried-over goal requirements paired with prior-experience evidence
     * (skip_reason, else a Known learner skill note, else neutral fallback text).
     *
     * @return list<array{label: string, evidence: string}>
     */
    public function carriedEvidence(Goal $goal, Learner $learner): array
    {
        $requirements = $goal->requirements()
            ->with('skill')
            ->where('gap_status', GapStatus::CarriesOver)
            ->orderBy('id')
            ->get();

        if ($requirements->isEmpty()) {
            return [];
        }

        $knownSkills = $learner->skills()
            ->where('intent', SkillIntent::Known)
            ->whereNotNull('evidence_note')
            ->get();

        /** @var array<int, string> $evidenceBySkillId */
        $evidenceBySkillId = [];
        /** @var array<string, string> $evidenceByCustomName */
        $evidenceByCustomName = [];

        foreach ($knownSkills as $knownSkill) {
            /** @var LearnerSkill $knownSkill */
            $note = trim((string) $knownSkill->evidence_note);
            if ($note === '') {
                continue;
            }

            if ($knownSkill->skill_id !== null) {
                $evidenceBySkillId[(int) $knownSkill->skill_id] ??= $note;
            } elseif ($knownSkill->custom_name !== null && trim($knownSkill->custom_name) !== '') {
                $evidenceByCustomName[mb_strtolower(trim($knownSkill->custom_name))] ??= $note;
            }
        }

        $items = [];
        foreach ($requirements as $requirement) {
            /** @var GoalRequirement $requirement */
            $label = $requirement->skill->name ?? $requirement->custom_skill_name ?? $requirement->capability_key;
            $skipReason = trim((string) $requirement->skip_reason);

            $learnerNote = '';
            if ($requirement->skill_id !== null) {
                $learnerNote = $evidenceBySkillId[(int) $requirement->skill_id] ?? '';
            } elseif ($requirement->custom_skill_name !== null && trim($requirement->custom_skill_name) !== '') {
                $learnerNote = $evidenceByCustomName[mb_strtolower(trim($requirement->custom_skill_name))] ?? '';
            }

            $evidence = $skipReason !== ''
                ? $skipReason
                : ($learnerNote !== '' ? $learnerNote : self::NEUTRAL_CARRIED_EVIDENCE);

            $items[] = [
                'label' => $label,
                'evidence' => $evidence,
            ];
        }

        return $items;
    }

    private function completeInTransaction(Connection $db, LearningStep $s, bool $ownsTransaction): void
    {
        try {
            $db->transaction(function () use ($s): void {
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
     * @param  Collection<int, LearningStep>  $steps
     */
    private function summarizeSteps(Collection $steps): ProgressSummary
    {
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
