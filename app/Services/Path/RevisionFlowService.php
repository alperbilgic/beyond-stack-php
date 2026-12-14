<?php

declare(strict_types=1);

namespace App\Services\Path;

use App\Data\GapItem;
use App\Data\GapReport;
use App\Data\PathRevisionPreview;
use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Models\Goal;
use App\Models\LearningPath;
use App\Models\LearningStep;
use App\Services\Gap\GapService;
use App\Services\Goals\GoalService;
use App\Services\Profile\ProfileService;
use Closure;
use DomainException;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Every change to an existing path goes through a preview the learner
 * applies (decision D6): a goal change, a gap change, Retry
 * personalization (decision D5) or a catalog review.
 *
 * prepare() writes nothing. It classifies the gap as recalculate would
 * store it (GapService::project), asks for a candidate with no transaction
 * open and compares it with the path. What it returns as "shown" is the
 * candidate with a fingerprint of everything the preview depends on: the
 * projected gap, the goal, the learner's profile and the path's steps.
 *
 * apply() never calls the LLM and never reads form data. In one short
 * transaction it checks that the fingerprint still matches, then stores the
 * gap (GapService::recalculate) and applies the shown candidate. When
 * anything changed, it applies nothing, so the learner confirms the new
 * preview first.
 *
 * A revision can change only the stored gap, for example a new requirement
 * the learner's profile already covers: the exercises stay the same, but
 * the gap change is still previewed and stored on apply.
 *
 * @phpstan-type Shown array{goal: int, path: int, fingerprint: string, candidate: array<string, mixed>}
 * @phpstan-type GapChanges array{added: list<GapItem>, removed: list<GapItem>, changed: list<array{from: GapItem, to: GapItem}>}
 */
final class RevisionFlowService
{
    /** The shown revision is now the path. */
    public const APPLIED = 'applied';

    /** The goal, gap, profile or path changed since the preview: nothing was applied. */
    public const CHANGED = 'changed';

    /** A newer path replaced the previewed one: nothing was applied. */
    public const SUPERSEDED = 'superseded';

    /** The goal has no path to revise. */
    public const NO_PATH = 'no_path';

    /** Tries of the applying transaction when another request holds the SQLite lock. */
    private const ATTEMPTS = 5;

    /** Back-off before the next try, multiplied by the try number. */
    private const BACKOFF_MS = 50;

    public function __construct(
        private readonly GapService $gap,
        private readonly GoalService $goals,
        private readonly ProfileService $profiles,
        private readonly PathGenerationService $paths,
        private readonly PathRevisionService $revisions,
        private readonly ConcurrencyErrorDetector $concurrency,
    ) {}

    /**
     * The goal's newest path: the one a revision applies to.
     */
    public function latestPath(Goal $goal): ?LearningPath
    {
        return $goal->paths()->latest('id')->first();
    }

    /**
     * The revision the learner previews, or null when the goal has no path.
     * Writes nothing; the LLM is called with no transaction open.
     *
     * @return array{path: LearningPath, preview: PathRevisionPreview, gapChanges: GapChanges, shown: Shown}|null
     */
    public function prepare(Goal $goal): ?array
    {
        $path = $this->latestPath($goal);
        if ($path === null) {
            return null;
        }

        $report = $this->gap->project($goal);
        $fingerprint = $this->fingerprint($goal, $path, $report);
        $candidate = $this->paths->candidate($goal, $report);

        return [
            'path' => $path,
            'preview' => $this->revisions->preview($path, $candidate),
            'gapChanges' => self::gapChanges($this->gap->report($goal), $report),
            'shown' => [
                'goal' => $goal->id,
                'path' => $path->id,
                'fingerprint' => $fingerprint,
                'candidate' => $candidate->toArray(),
            ],
        ];
    }

    /**
     * Applies the shown revision while nothing it depends on has changed.
     *
     * @param  Shown  $shown
     * @return self::APPLIED|self::CHANGED|self::SUPERSEDED|self::NO_PATH
     */
    public function apply(Goal $goal, array $shown): string
    {
        if ($shown['goal'] !== $goal->id) {
            return self::CHANGED;
        }

        try {
            return $this->inTransaction($goal->getConnection(), function () use ($goal, $shown): string {
                $current = Goal::query()->whereKey($goal->id)->firstOrFail();
                $path = $this->latestPath($current);
                if ($path === null) {
                    return self::NO_PATH;
                }
                if ($path->id !== $shown['path']) {
                    return self::SUPERSEDED;
                }
                if ($this->fingerprint($current, $path, $this->gap->project($current)) !== $shown['fingerprint']) {
                    return self::CHANGED;
                }

                $report = $this->gap->recalculate($current);
                $candidate = self::linked(PersonalizedPathResult::fromArray($shown['candidate']), $report);
                $this->revisions->apply($path, $this->revisions->preview($path, $candidate));

                return self::APPLIED;
            });
        } catch (DomainException) {
            return self::SUPERSEDED;
        }
    }

    /**
     * How the stored gap differs from the projected one: requirements
     * applying would add or drop, and ones whose classification changes.
     *
     * @return GapChanges
     */
    private static function gapChanges(GapReport $stored, GapReport $projected): array
    {
        $added = [];
        $changed = [];
        foreach ($projected->items as $item) {
            $before = $stored->byKey($item->capabilityKey);
            if ($before === null) {
                $added[] = $item;
            } elseif (self::comparable($before) !== self::comparable($item)) {
                $changed[] = ['from' => $before, 'to' => $item];
            }
        }

        $removed = array_values(array_filter(
            $stored->items,
            fn (GapItem $item): bool => $projected->byKey($item->capabilityKey) === null,
        ));

        return ['added' => $added, 'removed' => $removed, 'changed' => $changed];
    }

    /**
     * A gap item without its requirement id, which a projected requirement
     * does not have yet.
     *
     * @return array<string, mixed>
     */
    private static function comparable(GapItem $item): array
    {
        $array = $item->toArray();
        unset($array['requirementId']);

        return $array;
    }

    /**
     * Everything the preview depends on: the gap as recalculate would store
     * it, the goal, the learner's profile and the path with its steps.
     */
    private function fingerprint(Goal $goal, LearningPath $path, GapReport $report): string
    {
        $steps = $path->steps()->orderBy('id')->get()
            ->map(fn (LearningStep $s): array => [
                ...$s->only([
                    'id', 'outcome_key', 'skill_label', 'title', 'exercise', 'rationale', 'estimated_minutes',
                    'completion_criterion', 'is_optional', 'status', 'sort_order', 'goal_requirement_id',
                ]),
                'instructions' => $s->instructionList(),
            ])
            ->all();

        return hash('sha256', json_encode([
            $report->toArray(),
            $this->goals->context($goal)->toArray(),
            $this->profiles->context($goal->learner()->firstOrFail())->toArray(),
            $path->only(['id', 'generation_mode', 'fallback_reason', 'status']),
            $steps,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The candidate with each step linked to its stored requirement. A
     * requirement the preview only projected gets its id when recalculate
     * stores it.
     */
    private static function linked(PersonalizedPathResult $candidate, GapReport $report): PersonalizedPathResult
    {
        $steps = array_map(
            fn (PlannedStep $s): PlannedStep => new PlannedStep(
                $s->outcomeKey,
                $s->skillLabel,
                $s->title,
                $s->exercise,
                $s->rationale,
                $s->estimatedMinutes,
                $s->completionCriterion,
                $report->byKey($s->outcomeKey)?->requirementId,
                $s->isOptional,
                $s->instructions,
            ),
            $candidate->steps,
        );

        return new PersonalizedPathResult($steps, $candidate->mode, $candidate->fallbackReason);
    }

    /**
     * Runs the work in one transaction, retried with a back-off when another
     * request holds the SQLite lock. A failed commit can leave the SQLite
     * transaction open while Laravel's level is back at zero, so it is rolled
     * back before the next try. Inside a caller's transaction the error is
     * the caller's to handle, so there is one try only.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function inTransaction(Connection $db, Closure $work): mixed
    {
        $ownsTransaction = $db->transactionLevel() === 0;

        return retry(
            $ownsTransaction ? self::ATTEMPTS : 1,
            function () use ($db, $work, $ownsTransaction): mixed {
                try {
                    return $db->transaction($work);
                } catch (Throwable $e) {
                    if ($ownsTransaction && $db->transactionLevel() === 0 && $db->getPdo()->inTransaction()) {
                        $db->getPdo()->rollBack();
                    }

                    throw $e;
                }
            },
            fn (int $attempt): int => self::BACKOFF_MS * $attempt,
            fn (Throwable $e): bool => $this->concurrency->causedByConcurrencyError($e),
        );
    }
}
