<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Data\PathRevisionPreview;
use App\Data\PlannedStep;
use App\Enums\PathGenerationMode;
use App\Models\Goal;
use App\Models\LearningPath;
use App\Models\LearningStep;
use App\Services\Path\PathRevisionService;
use App\Services\Path\RevisionFlowService;
use App\Support\CurrentLearner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * The revision screens (decision D6). RevisionFlowService prepares and
 * applies a revision; this controller keeps each shown revision in the
 * session under its own token, so every preview form applies exactly the
 * revision it showed, and a token that was applied once is not applied
 * again.
 *
 * @phpstan-import-type Shown from RevisionFlowService
 *
 * @phpstan-type ShownEntry array{shown: Shown, applied: bool}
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

    /** Session key of the shown revisions, by token. */
    public const SHOWN_SESSION_KEY = 'revision_previews';

    /** Shown revisions kept per session; the oldest is dropped first. */
    private const KEPT_PREVIEWS = 10;

    /** Seconds a request may take on top of the LLM's own timeouts. */
    private const TIME_MARGIN_SECONDS = 15;

    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly RevisionFlowService $flow,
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

        self::allowLlmTime();
        $prepared = $this->flow->prepare($goalModel);
        if ($prepared === null) {
            return $this->noPath($goalModel);
        }

        $path = $prepared['path'];
        $preview = $prepared['preview'];
        $token = $this->keep($request, $prepared['shown']);

        $source = self::source($request->query('source'));
        $currentMode = self::mode($path->generation_mode);
        $candidateMode = $preview->candidate->mode;
        $modeChanges = $currentMode !== $candidateMode;
        $gapChanges = $prepared['gapChanges'];
        $gapChanged = $gapChanges['added'] !== [] || $gapChanges['removed'] !== [] || $gapChanges['changed'] !== [];

        return view('revisions.preview', [
            'goal' => $goalModel,
            'path' => $path,
            'token' => $token,
            'source' => $source,
            'heading' => $source !== null ? self::SOURCES[$source] : self::DEFAULT_HEADING,
            'preview' => $preview,
            'currentMode' => $currentMode,
            'candidateMode' => $candidateMode,
            'modeChanges' => $modeChanges,
            'gapChanges' => $gapChanges,
            'gapChanged' => $gapChanged,
            'canApply' => ! $preview->isEmpty() || $modeChanges || $gapChanged,
            'llmUnavailable' => $candidateMode === PathGenerationMode::BasicFallback,
            'llmStillUnavailable' => $candidateMode === PathGenerationMode::BasicFallback && $currentMode === PathGenerationMode::BasicFallback,
            ...$this->describe($path, $preview),
        ]);
    }

    public function apply(Request $request, int $goal): RedirectResponse
    {
        $goalModel = $this->goal($goal);
        $source = self::source($request->input('source'));
        $token = $request->input('preview');
        $token = is_string($token) ? $token : '';
        $entry = $token !== '' ? $this->shown($request, $token, $goalModel) : null;

        if ($entry === null) {
            if ($this->flow->latestPath($goalModel) === null) {
                return $this->noPath($goalModel);
            }

            return redirect()->route('revision.preview', ['goal' => $goalModel, 'source' => $source])
                ->with('status', 'Check this preview, then apply it.');
        }

        // A repeated submission of an applied form changes nothing.
        if ($entry['applied']) {
            return redirect()->route('path.show', $goalModel)
                ->with('status', 'This revision is already applied.');
        }

        $result = $this->flow->apply($goalModel, $entry['shown']);

        if ($result === RevisionFlowService::APPLIED) {
            $request->session()->put(self::SHOWN_SESSION_KEY.'.'.$token.'.applied', true);

            return redirect()->route('path.show', $goalModel)
                ->with('status', 'Revision applied. Your completed exercises still count.');
        }

        $request->session()->forget(self::SHOWN_SESSION_KEY.'.'.$token);

        return match ($result) {
            RevisionFlowService::SUPERSEDED => redirect()->route('path.show', $goalModel)
                ->with('status', 'A newer path replaced the one you previewed. Check it and revise it again if needed.'),
            RevisionFlowService::NO_PATH => $this->noPath($goalModel),
            default => redirect()->route('revision.preview', ['goal' => $goalModel, 'source' => $source])
                ->with('status', 'Your goal, skill gap or path changed since this preview. Check the new preview and apply it again.'),
        };
    }

    /**
     * Keeps the shown revision in the session under a new token.
     *
     * @param  Shown  $shown
     */
    private function keep(Request $request, array $shown): string
    {
        $kept = $request->session()->get(self::SHOWN_SESSION_KEY);
        $kept = is_array($kept) ? $kept : [];

        $token = Str::random(40);
        $kept[$token] = ['shown' => $shown, 'applied' => false];
        $request->session()->put(self::SHOWN_SESSION_KEY, array_slice($kept, -self::KEPT_PREVIEWS, null, true));

        return $token;
    }

    /**
     * The revision the token's preview showed for this goal.
     *
     * @return ShownEntry|null
     */
    private function shown(Request $request, string $token, Goal $goal): ?array
    {
        $kept = $request->session()->get(self::SHOWN_SESSION_KEY);
        $entry = is_array($kept) && array_key_exists($token, $kept) ? $kept[$token] : null;
        if (! is_array($entry) || ! is_array($entry['shown'] ?? null) || ! is_bool($entry['applied'] ?? null)) {
            return null;
        }

        $shown = $entry['shown'];
        if (($shown['goal'] ?? null) !== $goal->id
            || ! is_int($shown['path'] ?? null)
            || ! is_string($shown['fingerprint'] ?? null)
            || ! is_array($shown['candidate'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $candidate */
        $candidate = $shown['candidate'];

        return [
            'shown' => ['goal' => $goal->id, 'path' => $shown['path'], 'fingerprint' => $shown['fingerprint'], 'candidate' => $candidate],
            'applied' => $entry['applied'],
        ];
    }

    /**
     * The view's lists: stored steps by id, how each revised step changes,
     * and the path as it reads after the revision. A completed step keeps
     * its stored title, time and optional flag when the revision is applied,
     * so the "after" list shows those, not the candidate's. A revised row's
     * old and new instructions are step->instructionList() and
     * replacement->instructions.
     *
     * @return array{
     *     stepsById: Collection<int, LearningStep>,
     *     revisedItems: list<array{step: LearningStep, replacement: PlannedStep, retained: bool, returns: bool, textChanged: bool, instructionsChanged: bool, criterionChanged: bool, optionalChanged: bool, from: ?int, to: ?int}>,
     *     after: list<array{title: string, minutes: int, optional: bool, completed: bool, added: bool}>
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
                'instructionsChanged' => PathRevisionService::instructionsDiffer($step, $revised->replacement),
                'criterionChanged' => $step->completion_criterion !== $revised->replacement->completionCriterion,
                'optionalChanged' => (bool) $step->is_optional !== $revised->replacement->isOptional,
                'from' => $positionOf[$step->id] ?? null,
                'to' => $newPositionOf[$revised->replacement->outcomeKey] ?? null,
            ];
        }

        // Retained completed steps by outcome key, in candidate order.
        $completedByKey = [];
        foreach ($preview->retainedCompletedStepIds as $id) {
            $step = $stepsById->get($id);
            if ($step !== null) {
                $completedByKey[$step->outcome_key][] = $step;
            }
        }
        $addedKeys = [];
        foreach ($preview->added as $planned) {
            $addedKeys[$planned->outcomeKey] = true;
        }

        $after = [];
        foreach ($preview->candidate->steps as $planned) {
            $completed = isset($completedByKey[$planned->outcomeKey]) ? array_shift($completedByKey[$planned->outcomeKey]) : null;
            $after[] = $completed !== null
                ? ['title' => $completed->title, 'minutes' => $completed->estimated_minutes, 'optional' => (bool) $completed->is_optional, 'completed' => true, 'added' => false]
                : ['title' => $planned->title, 'minutes' => $planned->estimatedMinutes, 'optional' => $planned->isOptional, 'completed' => false, 'added' => isset($addedKeys[$planned->outcomeKey])];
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
            || (bool) $step->is_optional !== $planned->isOptional
            || PathRevisionService::instructionsDiffer($step, $planned);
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
