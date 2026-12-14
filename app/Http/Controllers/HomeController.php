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
        // A finished path is saved as completed (PATH Task 2) and stays on the dashboard.
        $path = $goal?->activePath()
            ?? $goal?->paths()->where('status', PathStatus::Completed)->latest('id')->first();
        $nextStep = $path?->steps()->where('status', StepStatus::Pending)->first();

        return view('home', [
            'learner' => $learner,
            'skillCount' => $learner->skills()->count(),
            'goal' => $goal,
            'path' => $path,
            'nextStep' => $nextStep,
        ]);
    }
}
