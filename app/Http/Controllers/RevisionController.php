<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Data\GapReport;
use App\Data\PathRevisionPreview;
use App\Data\PersonalizedPathResult;
use App\Data\PlannedStep;
use App\Enums\PathGenerationMode;
use App\Models\Goal;
use App\Models\LearningPath;
use App\Models\LearningStep;
use App\Services\Gap\GapService;
use App\Services\Goals\GoalService;
use App\Services\Path\PathGenerationService;
use App\Services\Path\PathRevisionService;
use App\Services\Profile\ProfileService;
use App\Support\CurrentLearner;
use Closure;
use DomainException;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Connection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Throwable;

/**
 * Every change to an existing path goes through a preview the learner
 * applies (decision D6): a goal change, a gap change, Retry
 * personalization (decision D5) or a catalog review.
 *
 * The LLM is called with no transaction open. The candidate shown in the
 * preview is kept in the session with a fingerprint of the goal, gap and
 * profile it came from; apply reuses it only while that fingerprint still
 * matches, so the learner gets the revision they saw and never one built
 * from form data. Apply then checks the fingerprint again inside its
 * transaction, so a goal or gap changed meanwhile is not applied.
 */
final class RevisionController extends Controller
{
    /** The places a revision starts from. The source only sets the heading. */
    public const SOURCES = [
        'goal' => 'Preview your goal change',
        'gap' => 'Preview your skill gap change',
        'retry' => 'Preview personalization',
        'review' => 'Preview catalog review changes',
    ];

    public const DEFAULT_HEADING = 'Preview path changes';

    /** Session key of the candidate the last preview showed. */
    public const CANDIDATE_SESSION_KEY = 'revision_candidate';

    /** Tries of a write when another request holds the SQLite lock. */
    private const ATTEMPTS = 5;

    /** Back-off before the next try, multiplied by the try number. */
    private const BACKOFF_MS = 50;

    /** Seconds a request may take on top of the LLM's own timeouts. */
    private const TIME_MARGIN_SECONDS = 15;

    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly GapService $gap,
        private readonly GoalService $goals,
        private readonly ProfileService $profiles,
        private readonly PathGenerationService $paths,
        private readonly PathRevisionService $revisions,
        private readonly ConcurrencyErrorDetector $concurrency,
    ) {}

    /**
     * Retry personalization: the preview asks the LLM again.
     */
    public function retry(int $goal): RedirectResponse
    {
        $goalModel = $this->goal($goal);

        return redirect()->route('revision.preview', ['goal' => $goalModel, 'source' => 'retry']);
    }

    public function preview(Request $request, int $goal): View|RedirectResponse
    {
        $goalModel = $this->goal($goal);
        $path = $this->latestPath($goalModel);
        if ($path === null) {
            return $this->noPath($goalModel);
        }

        self::allowLlmTime();
        $report = $this->recalculate($goalModel);
        $candidate = $this->paths->candidate($goalModel, $report);
        $preview = $this->revisions->preview($path, $candidate);

        $request->session()->put(self::CANDIDATE_SESSION_KEY, [
            'goal' => $goalModel->id,
            'path' => $path->id,
            'fingerprint' => $this->fingerprint($goalModel, $report),
            'candidate' => $candidate->toArray(),
        ]);

        $source = self::source($request->query('source'));
        $currentMode = self::mode($path->generation_mode);
        $modeChanges = $currentMode !== $candidate->mode;

        return view('revisions.preview', [
            'goal' => $goalModel,
            'path' => $path,
            'source' => $source,
            'heading' => $source !== null ? self::SOURCES[$source] : self::DEFAULT_HEADING,
            'preview' => $preview,
            'currentMode' => $currentMode,
            'candidateMode' => $candidate->mode,
            'modeChanges' => $modeChanges,
            'canApply' => ! $preview->isEmpty() || $modeChanges,
            'llmStillUnavailable' => $source === 'retry' && $candidate->mode === PathGenerationMode::BasicFallback,
            ...$this->describe($path, $preview),
        ]);
    }

    public function apply(Request $request, int $goal): RedirectResponse
    {
        $goalModel = $this->goal($goal);
        $path = $this->latestPath($goalModel);
        if ($path === null) {
            return $this->noPath($goalModel);
        }

        self::allowLlmTime();
        $source = self::source($request->input('source'));
        $report = $this->recalculate($goalModel);
        $fingerprint = $this->fingerprint($goalModel, $report);
        $candidate = $this->shownCandidate($request, $goalModel, $path, $fingerprint)
            ?? $this->paths->candidate($goalModel, $report);

        try {
            $applied = $this->inTransaction(
                $goalModel->getConnection(),
                function () use ($goalModel, $path, $candidate, $fingerprint): bool {
                    $current = Goal::query()->whereKey($goalModel->id)->firstOrFail();
                    if ($this->fingerprint($current, $this->gap->recalculate($current)) !== $fingerprint) {
                        return false;
                    }

                    $this->revisions->apply($path, $this->revisions->preview($path, $candidate));

                    return true;
                },
            );
        } catch (DomainException) {
            return redirect()->route('path.show', $goalModel)
                ->with('status', 'A newer path replaced the one you previewed. Check it and revise it again if needed.');
        }

        if (! $applied) {
            return redirect()->route('revision.preview', ['goal' => $goalModel, 'source' => $source])
                ->with('status', 'Your goal or skill gap changed while the revision was prepared. Check the new preview and apply it again.');
        }

        $request->session()->forget(self::CANDIDATE_SESSION_KEY);

        return redirect()->route('path.show', $goalModel)
            ->with('status', 'Revision applied. Your completed exercises still count.');
    }

    /**
     * The candidate the learner was shown, while the goal, gap and profile it
     * came from are unchanged.
     */
    private function shownCandidate(Request $request, Goal $goal, LearningPath $path, string $fingerprint): ?PersonalizedPathResult
    {
        $shown = $request->session()->get(self::CANDIDATE_SESSION_KEY);
        if (! is_array($shown)
            || ($shown['goal'] ?? null) !== $goal->id
            || ($shown['path'] ?? null) !== $path->id
            || ($shown['fingerprint'] ?? null) !== $fingerprint
            || ! is_array($shown['candidate'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $candidate */
        $candidate = $shown['candidate'];

        return PersonalizedPathResult::fromArray($candidate);
    }

    /**
     * What the candidate is generated from: the gap, the goal and the
     * learner's profile.
     */
    private function fingerprint(Goal $goal, GapReport $report): string
    {
        return hash('sha256', json_encode([
            $report->toArray(),
            $this->goals->context($goal)->toArray(),
            $this->profiles->context($goal->learner()->firstOrFail())->toArray(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The view's lists: stored steps by id, how each revised step changes,
     * and the path as it would read after the revision.
     *
     * @return array{
     *     stepsById: Collection<int, LearningStep>,
     *     revisedItems: list<array{step: LearningStep, replacement: PlannedStep, retained: bool, returns: bool, textChanged: bool, from: ?int, to: ?int}>,
     *     after: list<array{planned: PlannedStep, completed: bool, added: bool}>
     * }
     */
    private function describe(LearningPath $path, PathRevisionPreview $preview): array
    {
        /** @var Collection<int, LearningStep> $stepsById */
        $stepsById = $path->steps()->get()->keyBy('id');
        $current = $stepsById
            ->reject(fn (LearningStep $s): bool => PathRevisionService::isNoLongerPartOfGoal($s))
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->values();

        $positionOf = [];
        foreach ($current as $index => $step) {
            $positionOf[$step->id] = $index + 1;
        }
        $newPositionOf = [];
        foreach ($preview->candidate->steps as $index => $planned) {
            $newPositionOf[$planned->outcomeKey] ??= $index + 1;
        }

        $retained = array_flip($preview->retainedCompletedStepIds);
        $revisedItems = [];
        foreach ($preview->revised as $revised) {
            $step = $stepsById->get($revised->stepId);
            if ($step === null) {
                continue;
            }
            $revisedItems[] = [
                'step' => $step,
                'replacement' => $revised->replacement,
                'retained' => isset($retained[$step->id]),
                'returns' => PathRevisionService::isNoLongerPartOfGoal($step),
                'textChanged' => self::textChanged($step, $revised->replacement),
                'from' => $positionOf[$step->id] ?? null,
                'to' => $newPositionOf[$revised->replacement->outcomeKey] ?? null,
            ];
        }

        $completedKeys = [];
        foreach ($preview->retainedCompletedStepIds as $id) {
            $step = $stepsById->get($id);
            if ($step !== null) {
                $completedKeys[$step->outcome_key] = true;
            }
        }
        $addedKeys = [];
        foreach ($preview->added as $planned) {
            $addedKeys[$planned->outcomeKey] = true;
        }

        $after = [];
        foreach ($preview->candidate->steps as $planned) {
            $after[] = [
                'planned' => $planned,
                'completed' => isset($completedKeys[$planned->outcomeKey]),
                'added' => isset($addedKeys[$planned->outcomeKey]),
            ];
        }

        return ['stepsById' => $stepsById, 'revisedItems' => $revisedItems, 'after' => $after];
    }

    private static function textChanged(LearningStep $step, PlannedStep $planned): bool
    {
        return $step->title !== $planned->title
            || $step->exercise !== $planned->exercise
            || $step->rationale !== $planned->rationale
            || $step->completion_criterion !== $planned->completionCriterion
            || $step->skill_label !== $planned->skillLabel
            || $step->estimated_minutes !== $planned->estimatedMinutes
            || (bool) $step->is_optional !== $planned->isOptional;
    }

    private function recalculate(Goal $goal): GapReport
    {
        return $this->inTransaction($goal->getConnection(), fn (): GapReport => $this->gap->recalculate($goal));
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

    /**
     * One LLM call can take the client's timeout on every try, which is more
     * than PHP's usual 30 second limit. An unlimited run stays unlimited.
     */
    private static function allowLlmTime(): void
    {
        $needed = config()->integer('llm.timeout_seconds') * (config()->integer('llm.max_retries') + 1) + self::TIME_MARGIN_SECONDS;
        $limit = (int) ini_get('max_execution_time');

        if ($limit !== 0 && $limit < $needed) {
            set_time_limit($needed);
        }
    }

    private function noPath(Goal $goal): RedirectResponse
    {
        return redirect()->route('gap.show', $goal)
            ->with('status', 'This goal has no path yet. Choose Build my path first.');
    }

    /**
     * The goal's newest path: the one a revision applies to.
     */
    private function latestPath(Goal $goal): ?LearningPath
    {
        return $goal->paths()->latest('id')->first();
    }

    /**
     * The goal, resolved inside the current learner's scope.
     */
    private function goal(int $id): Goal
    {
        return $this->currentLearner->require()->goals()->findOrFail($id);
    }

    /**
     * @return key-of<self::SOURCES>|null
     */
    private static function source(mixed $value): ?string
    {
        return is_string($value) && array_key_exists($value, self::SOURCES) ? $value : null;
    }

    private static function mode(mixed $value): PathGenerationMode
    {
        return $value instanceof PathGenerationMode ? $value : PathGenerationMode::from((string) $value);
    }
}
