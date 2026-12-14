<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\UpdateBudgetRequest;
use App\Services\Budget\DailyBudgetService;
use App\Support\CurrentLearner;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;

/**
 * Updates the current learner's optional daily time budget (D7).
 */
final class BudgetController extends Controller
{
    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly DailyBudgetService $budget,
    ) {}

    public function update(UpdateBudgetRequest $request): RedirectResponse
    {
        $learner = $this->currentLearner->require();
        $minutes = $request->dailyBudgetMinutes();

        $this->budget->updateBudget($learner, $minutes);
        $this->budget->touch($learner, CarbonImmutable::today());

        $status = $minutes === null
            ? 'Daily time budget cleared. Showing full exercises.'
            : "Daily time budget set to {$minutes} minutes.";

        return redirect()
            ->back(fallback: route('home'))
            ->with('status', $status);
    }
}
