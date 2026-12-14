<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PathStatus;
use App\Enums\StepStatus;
use App\Support\CurrentLearner;
use Illuminate\View\View;

/**
 * The dashboard: the current learner's profile, goal and next exercise.
 */
final class HomeController extends Controller
{
    public function __invoke(CurrentLearner $currentLearner): View
    {
        $learner = $currentLearner->require();
        $goal = $learner->currentGoal();
        $activePath = $goal?->activePath();
        // Only an active path has a next exercise.
        $nextStep = $activePath?->steps()->where('status', StepStatus::Pending)->first();
        // A finished path is saved as completed (PATH Task 2) and stays on the
        // dashboard. It can still hold pending optional exercises.
        $completedPath = $activePath === null
            ? $goal?->paths()->where('status', PathStatus::Completed)->latest('id')->first()
            : null;
        $openOptionalSteps = $completedPath?->steps()
            ->where('status', StepStatus::Pending)
            ->where('is_optional', true)
            ->count() ?? 0;

        return view('home', [
            'learner' => $learner,
            'skillCount' => $learner->skills()->count(),
            'goal' => $goal,
            'path' => $activePath ?? $completedPath,
            'pathCompleted' => $completedPath !== null,
            'nextStep' => $nextStep,
            'openOptionalSteps' => $openOptionalSteps,
        ]);
    }
}
