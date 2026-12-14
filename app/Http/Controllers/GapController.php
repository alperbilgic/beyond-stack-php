<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Data\GapItem;
use App\Data\GapReport;
use App\Enums\GapStatus;
use App\Enums\GoalStatus;
use App\Http\Requests\AddTargetRequest;
use App\Http\Requests\ClarifyRequest;
use App\Http\Requests\MarkKnownRequest;
use App\Http\Requests\NarrowOutcomeRequest;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Skill;
use App\Services\Capabilities\CapabilityLibrary;
use App\Services\Gap\GapEditService;
use App\Services\Gap\GapService;
use App\Services\Path\PathGenerationService;
use App\Support\CurrentLearner;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Connection;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Throwable;

/**
 * The gap page: the agreed outcome above the editable gap, the learner's
 * edits on it (decision D4) and Build my path.
 */
final class GapController extends Controller
{
    /** Session flash key of the last essential exclusion: requirement id and affected outcome part. */
    public const EXCLUSION_FLASH = 'gap_exclusion';

    /** The requirement whose carry-over the learner corrects by answering the clarifying question. */
    private const REQUEST_BASICS = 'http:request-basics';

    /** Tries of a Build my path step when another request holds the SQLite lock. */
    private const BUILD_ATTEMPTS = 5;

    /** Back-off before the next try, multiplied by the try number. */
    private const BACKOFF_MS = 50;

    /** Seconds a request may take on top of the LLM's own timeouts. */
    private const TIME_MARGIN_SECONDS = 15;

    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly GapService $gap,
        private readonly GapEditService $edits,
        private readonly PathGenerationService $paths,
        private readonly CapabilityLibrary $library,
        private readonly ConcurrencyErrorDetector $concurrency,
    ) {}

    public function show(int $goal): View
    {
        $goalModel = $this->goal($goal);
        $isDraft = self::goalStatus($goalModel->status) === GoalStatus::Draft;

        // A draft follows its latest outcome and profile; later the stored gap is only read.
        $report = $isDraft ? $this->gap->recalculate($goalModel) : $this->gap->report($goalModel);
        $outcome = trim((string) $goalModel->agreed_outcome);
        $warnings = $this->essentialWarnings($report);

        return view('gap.show', [
            'goal' => $goalModel,
            'report' => $report,
            'outcome' => $outcome !== '' ? $outcome : null,
            'essentialWarnings' => $warnings,
            // An excluded essential requirement means the outcome cannot be shown as written.
            'showCoverage' => $report->fullyCovered && $warnings === [],
            'showUnavailableNotice' => $isDraft && $goalModel->fallback_reason !== null,
            'hasPath' => $goalModel->paths()->exists(),
            'questionKey' => self::REQUEST_BASICS,
            'skills' => Skill::query()->where('is_catalog', true)->orderBy('name')->get(),
        ]);
    }

    public function buildPath(int $goal): RedirectResponse
    {
        $goalModel = $this->goal($goal);

        if (trim((string) $goalModel->agreed_outcome) === '') {
            return redirect()->route('goals.outcome', $goalModel)
                ->with('status', 'Write the outcome you want to reach before building your path.');
        }

        if (self::goalStatus($goalModel->status) === GoalStatus::Completed) {
            return redirect()->route('path.show', $goalModel);
        }

        // An established path changes only through a preview the learner applies (D6).
        if (self::goalStatus($goalModel->status) === GoalStatus::Active && $goalModel->activePath() !== null) {
            return redirect()->route('revision.preview', ['goal' => $goalModel, 'source' => 'gap']);
        }

        self::allowLlmTime();
        $db = $goalModel->getConnection();
        $report = $this->retryOnContention($db, fn (): GapReport => $this->gap->recalculate($goalModel));

        if ($report->items === []) {
            return redirect()->route('gap.show', $goalModel)
                ->with('status', 'Add at least one target skill or write a more specific outcome before building your path.');
        }

        if ($report->actionable() === []) {
            return redirect()->route('gap.show', $goalModel)
                ->with('status', 'Every in-scope skill is already covered or out of scope. Add a skill or refine the outcome before building your path.');
        }

        // Generated outside any transaction, persisted only while the goal is
        // not completed and its gap is still the one the exercises came from.
        // The gap is derived afresh, so an outcome saved meanwhile (which does
        // not recalculate) is not judged by its old requirements.
        $path = $this->paths->build($goalModel, $report, fn (Goal $g): GapReport => $this->gap->recalculate($g));

        if ($path === null && self::goalStatus($goalModel->refresh()->status) !== GoalStatus::Completed) {
            return redirect()->route('gap.show', $goalModel)
                ->with('status', 'Your gap changed while your path was being built. Check it and choose Build my path again.');
        }

        return redirect()->route('path.show', $goalModel);
    }

    public function markKnown(MarkKnownRequest $request): RedirectResponse
    {
        $goal = $request->goal();
        $skill = $request->skill();
        $level = $request->level();

        $this->edits->markKnown($goal, $skill, $level);

        return redirect()->route('gap.show', $goal)
            ->with('status', "Updated {$skill->name} in your profile: {$level->label()}.");
    }

    public function addTarget(AddTargetRequest $request): RedirectResponse
    {
        $goal = $request->goal();
        $skill = $request->skill();

        $landing = $this->requirementForTarget($goal, $skill);
        $report = $this->edits->addTarget($goal, $skill);

        $status = $landing !== null && $this->isExcludedAfterEdit($report, $landing)
            ? self::labelOf($report, $landing).' is already part of this goal but out of scope. Use Restore to bring it back.'
            : "{$skill->name} is now part of this goal.";

        return redirect()->route('gap.show', $goal)->with('status', $status);
    }

    public function narrow(NarrowOutcomeRequest $request): RedirectResponse
    {
        $goal = $request->goal();

        $this->edits->narrowOutcome($goal, $request->outcome());

        return redirect()->route('gap.show', $goal)->with('status', 'Outcome narrowed. The gap now follows it.');
    }

    public function exclude(int $goal, int $requirement): RedirectResponse
    {
        $goalModel = $this->goal($goal);
        $row = $this->requirement($goalModel, $requirement);

        $result = $this->edits->exclude($row);
        $label = self::labelOf($result->report, $row);

        $redirect = redirect()->route('gap.show', $goalModel)
            ->with('status', "{$label} is out of scope for this goal. Your profile is unchanged.");

        return $result->wasEssential
            ? $redirect->with(self::EXCLUSION_FLASH, ['requirement' => $row->id, 'part' => $result->affectedOutcomePart])
            : $redirect;
    }

    public function restore(int $goal, int $requirement): RedirectResponse
    {
        $goalModel = $this->goal($goal);
        $row = $this->requirement($goalModel, $requirement);

        $label = self::labelOf($this->edits->restore($row), $row);

        return redirect()->route('gap.show', $goalModel)->with('status', "{$label} is back in scope.");
    }

    public function clarify(ClarifyRequest $request): RedirectResponse
    {
        $goal = $request->goal();
        $row = $request->requirement();

        if ($request->answer() === ClarifyRequest::SKIP) {
            $this->edits->skipClarification($row);
            $status = 'Question skipped: you start with an optional introductory exercise.';
        } else {
            $this->edits->answerClarification($row, $request->answer() === ClarifyRequest::YES);
            $status = 'Answer saved. The gap now follows it.';
        }

        return redirect()->route('gap.show', $goal)->with('status', $status);
    }

    /**
     * One warning per excluded essential requirement. The part of the outcome
     * it affects is known only right after the exclusion; otherwise the view
     * shows a general warning.
     *
     * @return list<array{item: GapItem, part: ?string}>
     */
    private function essentialWarnings(GapReport $report): array
    {
        $flash = session(self::EXCLUSION_FLASH);
        $flashedId = is_array($flash) ? ($flash['requirement'] ?? null) : null;
        $flashedPart = is_array($flash) && is_string($flash['part'] ?? null) ? $flash['part'] : null;

        $warnings = [];
        foreach ($report->items as $item) {
            if ($item->status === GapStatus::Excluded && $item->isEssential) {
                $warnings[] = [
                    'item' => $item,
                    'part' => $item->requirementId === $flashedId ? $flashedPart : null,
                ];
            }
        }

        return $warnings;
    }

    /**
     * The requirement GapEditService::addTarget works on for this skill: the
     * goal's first requirement on the same catalog skill, else the one under
     * the skill's capability key (the first curated capability that practises
     * the skill, else its generic capability). Null when the edit adds one.
     */
    private function requirementForTarget(Goal $goal, Skill $skill): ?GoalRequirement
    {
        $bySkill = $goal->requirements()->where('skill_id', $skill->id)->orderBy('id')->first();
        if ($bySkill !== null) {
            return $bySkill;
        }

        $key = $this->library->genericFor($skill->name)->key;
        foreach ($this->library->all() as $capability) {
            if (in_array($skill->name, $capability->catalogSkillNames, true)) {
                $key = $capability->key;
                break;
            }
        }

        return $goal->requirements()->where('capability_key', $key)->orderBy('id')->first();
    }

    /**
     * The landing requirement's status as the edit left it: from the edit's
     * report, else (a target the report hides) from the stored row.
     */
    private function isExcludedAfterEdit(GapReport $report, GoalRequirement $landing): bool
    {
        foreach ($report->items as $item) {
            if ($item->requirementId === $landing->id) {
                return $item->status === GapStatus::Excluded;
            }
        }

        $row = $landing->fresh();

        return $row !== null && self::gapStatus($row->gap_status) === GapStatus::Excluded;
    }

    /**
     * Runs work that owns its SQLite transaction, retrying with a back-off
     * when another request holds the lock. A failed commit can leave the
     * SQLite transaction open while Laravel's level is back at zero, so it is
     * rolled back before the next try. Inside a caller's transaction the
     * error is the caller's to handle, so there is one try only.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function retryOnContention(Connection $db, callable $work): mixed
    {
        $ownsTransaction = $db->transactionLevel() === 0;

        return retry(
            $ownsTransaction ? self::BUILD_ATTEMPTS : 1,
            function () use ($db, $work, $ownsTransaction): mixed {
                try {
                    return $work();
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
     * Generating the path can take the LLM client's timeout on every try,
     * which is more than PHP's usual 30 second limit. An unlimited run stays
     * unlimited.
     */
    private static function allowLlmTime(): void
    {
        $needed = config()->integer('llm.timeout_seconds') * (config()->integer('llm.max_retries') + 1) + self::TIME_MARGIN_SECONDS;
        $limit = (int) ini_get('max_execution_time');

        if ($limit !== 0 && $limit < $needed) {
            set_time_limit($needed);
        }
    }

    private static function labelOf(GapReport $report, GoalRequirement $row): string
    {
        foreach ($report->items as $item) {
            if ($item->requirementId === $row->id) {
                return $item->skillLabel;
            }
        }

        return $row->custom_skill_name ?? $row->capability_key;
    }

    /**
     * The goal, resolved inside the current learner's scope.
     */
    private function goal(int $id): Goal
    {
        return $this->currentLearner->require()->goals()->findOrFail($id);
    }

    /**
     * The requirement, resolved inside the goal.
     */
    private function requirement(Goal $goal, int $id): GoalRequirement
    {
        return $goal->requirements()->findOrFail($id);
    }

    private static function gapStatus(mixed $value): GapStatus
    {
        return $value instanceof GapStatus ? $value : GapStatus::from((string) $value);
    }

    private static function goalStatus(mixed $value): GoalStatus
    {
        return $value instanceof GoalStatus ? $value : GoalStatus::from((string) $value);
    }
}
