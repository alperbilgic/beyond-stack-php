<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\InterpretationMode;
use App\Enums\RequirementSource;
use App\Http\Requests\UpdateGoalRequest;
use App\Models\Goal;
use App\Services\Capabilities\CapabilityLibrary;
use App\Services\Catalog\SkillMatcher;
use App\Services\Gap\GapService;
use App\Services\Goals\GoalInterpreter;
use App\Services\Goals\GoalService;
use App\Support\CurrentLearner;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Changes the outcome of a goal that already has a path. The path itself
 * changes only through the revision preview (decision D6).
 */
final class GoalEditController extends Controller
{
    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly GoalService $goals,
        private readonly GapService $gap,
        private readonly GoalInterpreter $interpreter,
        private readonly CapabilityLibrary $capabilities,
        private readonly SkillMatcher $matcher,
    ) {}

    public function edit(int $goal): View|RedirectResponse
    {
        $goalModel = $this->goal($goal);

        // A draft without a path is still edited on its outcome page.
        if ($this->goals->isEditable($goalModel)) {
            return redirect()->route('goals.outcome', $goalModel);
        }

        return view('goals.edit', [
            'goal' => $goalModel,
            'hasPath' => $goalModel->paths()->exists(),
        ]);
    }

    public function update(UpdateGoalRequest $request): RedirectResponse
    {
        $goal = $request->goal();
        $outcome = $request->outcome();

        $this->goals->updateOutcome($goal, $outcome, $request->scopeNotes());

        if (! $goal->paths()->exists()) {
            $this->inferTargetsWhenUnmatched($goal, $outcome);
            $this->gap->recalculate($goal);

            return redirect()->route('gap.show', $goal)->with('status', 'Outcome saved. The gap now follows it.');
        }

        return redirect()->route('revision.preview', ['goal' => $goal, 'source' => 'goal'])
            ->with('status', 'Outcome saved. Your path changes only when you apply the revision below.');
    }

    /**
     * For a goal with no path yet, ask the interpreter for catalog target skills
     * when the goal has no learner-selected target/added requirements and the
     * updated outcome matches neither curated capabilities nor deterministic
     * catalog/concept skills. Any LLM unavailability falls back silently to
     * GapService's deterministic outcome fallback.
     */
    private function inferTargetsWhenUnmatched(Goal $goal, string $outcome): void
    {
        if ($goal->requirements()->whereIn('source', [RequirementSource::Target, RequirementSource::Added])->exists()) {
            return;
        }

        if ($this->capabilities->matchOutcome($outcome) !== []
            || $this->matcher->findInText($outcome) !== []
            || $this->capabilities->outcomeConceptSkills($outcome) !== []) {
            return;
        }

        $interpretation = $this->interpreter->interpret($outcome, []);
        if ($interpretation->mode === InterpretationMode::Llm && $interpretation->targetSkillIds !== []) {
            $this->goals->syncTargets($goal, $interpretation->targetSkillIds);
        }
    }

    /**
     * The goal, resolved inside the current learner's scope.
     */
    private function goal(int $id): Goal
    {
        return $this->currentLearner->require()->goals()->findOrFail($id);
    }
}
