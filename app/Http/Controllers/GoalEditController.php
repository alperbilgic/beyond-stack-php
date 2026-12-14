<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\UpdateGoalRequest;
use App\Models\Goal;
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

        $this->goals->updateOutcome($goal, $request->outcome(), $request->scopeNotes());

        if (! $goal->paths()->exists()) {
            return redirect()->route('gap.show', $goal)->with('status', 'Outcome saved. The gap now follows it.');
        }

        return redirect()->route('revision.preview', ['goal' => $goal, 'source' => 'goal'])
            ->with('status', 'Outcome saved. Your path changes only when you apply the revision below.');
    }

    /**
     * The goal, resolved inside the current learner's scope.
     */
    private function goal(int $id): Goal
    {
        return $this->currentLearner->require()->goals()->findOrFail($id);
    }
}
