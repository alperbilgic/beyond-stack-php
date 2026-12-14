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
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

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

    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly GapService $gap,
        private readonly GapEditService $edits,
        private readonly PathGenerationService $paths,
        private readonly CapabilityLibrary $library,
    ) {}

    public function show(int $goal): View
    {
        $goalModel = $this->goal($goal);
        $isDraft = self::goalStatus($goalModel->status) === GoalStatus::Draft;

        // A draft follows its latest outcome and profile; later the stored gap is only read.
        $report = $isDraft ? $this->gap->recalculate($goalModel) : $this->gap->report($goalModel);
        $outcome = trim((string) $goalModel->agreed_outcome);

        return view('gap.show', [
            'goal' => $goalModel,
            'report' => $report,
            'outcome' => $outcome !== '' ? $outcome : null,
            'essentialWarnings' => $this->essentialWarnings($report),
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

        $status = self::goalStatus($goalModel->status);
        if ($status === GoalStatus::Completed) {
            return redirect()->route('path.show', $goalModel);
        }

        $report = $this->gap->recalculate($goalModel);
        $this->paths->generate($goalModel, $report);

        if ($status === GoalStatus::Draft) {
            $goalModel->update(['status' => GoalStatus::Active]);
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

        $excluded = $this->excludedItemFor($this->edits->addTarget($goal, $skill), $skill);
        $status = $excluded !== null
            ? "{$excluded->skillLabel} is already part of this goal but out of scope. Use Restore to bring it back."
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
     * The excluded item that an added target landed on: the same catalog
     * skill, or a curated capability that practises it.
     */
    private function excludedItemFor(GapReport $report, Skill $skill): ?GapItem
    {
        foreach ($report->items as $item) {
            if ($item->status !== GapStatus::Excluded) {
                continue;
            }

            if ($item->skillId === $skill->id
                || ($this->library->has($item->capabilityKey)
                    && in_array($skill->name, $this->library->get($item->capabilityKey)->catalogSkillNames, true))) {
                return $item;
            }
        }

        return null;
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

    private static function goalStatus(mixed $value): GoalStatus
    {
        return $value instanceof GoalStatus ? $value : GoalStatus::from((string) $value);
    }
}
