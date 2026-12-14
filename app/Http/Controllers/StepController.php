<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Goal;
use App\Models\LearningStep;
use App\Services\Path\ProgressService;
use App\Support\CurrentLearner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;

/**
 * Handles step completion actions scoped to the current learner.
 */
final class StepController extends Controller
{
    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly ProgressService $progress,
    ) {}

    public function complete(int $step): RedirectResponse
    {
        $learner = $this->currentLearner->require();

        /** @var LearningStep $stepModel */
        $stepModel = LearningStep::query()
            ->whereKey($step)
            ->whereHas(
                'path.goal',
                /** @param Builder<Goal> $query */
                static function (Builder $query) use ($learner): void {
                    $query->where('learner_id', $learner->getKey());
                },
            )
            ->firstOrFail();

        $this->progress->complete($stepModel);

        $path = $stepModel->path()->firstOrFail();

        return redirect()
            ->route('path.show', $path->goal_id)
            ->with('status', "Marked \"{$stepModel->title}\" complete.");
    }
}
