<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PathGenerationMode;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\LearningStep;
use App\Services\Path\ProgressService;
use App\Support\CurrentLearner;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Displays a learner's learning path, next actionable exercise and progress.
 */
final class PathController extends Controller
{
    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly ProgressService $progress,
    ) {}

    public function show(int $goal): View
    {
        $learner = $this->currentLearner->require();
        /** @var Goal $goalModel */
        $goalModel = $learner->goals()->findOrFail($goal);

        $path = $goalModel->activePath()
            ?? $goalModel->paths()->latest('id')->first();

        $carriedItems = $this->progress->carriedEvidence($goalModel, $learner);
        $outcomeText = trim((string) $goalModel->agreed_outcome) !== ''
            ? (string) $goalModel->agreed_outcome
            : $goalModel->raw_input;

        if ($path === null) {
            return view('path.show', [
                'goal' => $goalModel,
                'outcomeText' => $outcomeText,
                'path' => null,
                'steps' => new Collection,
                'summary' => null,
                'nextStep' => null,
                'completedSteps' => new Collection,
                'openOptionalSteps' => new Collection,
                'historySteps' => new Collection,
                'carriedItems' => $carriedItems,
                'progressPercent' => 0,
                'isBasicFallback' => false,
                'modeLabel' => null,
            ]);
        }

        // History entries a revision left for credit are listed apart from the current steps.
        $steps = $this->progress->currentSteps($path);
        $historySteps = $this->progress->historySteps($path);
        $summary = $this->progress->summary($path);
        $nextStep = $summary->nextStepId !== null
            ? $steps->firstWhere('id', $summary->nextStepId)
            : null;
        $completedSteps = $steps
            ->filter(fn (LearningStep $step): bool => self::stepStatus($step->status) === StepStatus::Completed)
            ->values();
        $openOptionalSteps = $steps
            ->filter(fn (LearningStep $step): bool => (bool) $step->is_optional && self::stepStatus($step->status) === StepStatus::Pending)
            ->values();

        $mode = self::generationMode($path->generation_mode);

        return view('path.show', [
            'goal' => $goalModel,
            'outcomeText' => $outcomeText,
            'path' => $path,
            'steps' => $steps,
            'summary' => $summary,
            'nextStep' => $nextStep,
            'completedSteps' => $completedSteps,
            'openOptionalSteps' => $openOptionalSteps,
            'historySteps' => $historySteps,
            'carriedItems' => $carriedItems,
            'progressPercent' => $this->progress->progressPercent($path),
            'isBasicFallback' => $mode === PathGenerationMode::BasicFallback,
            'modeLabel' => $mode->label(),
        ]);
    }

    private static function stepStatus(mixed $value): StepStatus
    {
        return $value instanceof StepStatus ? $value : StepStatus::from((string) $value);
    }

    private static function generationMode(mixed $value): PathGenerationMode
    {
        return $value instanceof PathGenerationMode ? $value : PathGenerationMode::from((string) $value);
    }
}
