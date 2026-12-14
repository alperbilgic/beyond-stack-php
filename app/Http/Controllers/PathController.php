<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\GapStatus;
use App\Enums\PathGenerationMode;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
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

        $carriedItems = $this->carriedItems($goalModel, $learner);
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
                'carriedItems' => $carriedItems,
                'progressPercent' => 0,
                'isBasicFallback' => false,
                'modeLabel' => null,
            ]);
        }

        $steps = $path->steps()->get();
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
            'carriedItems' => $carriedItems,
            'progressPercent' => $this->progressPercent($steps, $completedSteps->count(), $summary->isComplete),
            'isBasicFallback' => $mode === PathGenerationMode::BasicFallback,
            'modeLabel' => $mode->label(),
        ]);
    }

    /**
     * @return list<array{label: string, evidence: string}>
     */
    private function carriedItems(Goal $goal, Learner $learner): array
    {
        $requirements = $goal->requirements()
            ->with('skill')
            ->where('gap_status', GapStatus::CarriesOver)
            ->orderBy('id')
            ->get();

        if ($requirements->isEmpty()) {
            return [];
        }

        /** @var array<int, string> $evidenceBySkillId */
        $evidenceBySkillId = $learner->skills()
            ->whereNotNull('skill_id')
            ->whereNotNull('evidence_note')
            ->pluck('evidence_note', 'skill_id')
            ->all();

        $items = [];
        foreach ($requirements as $requirement) {
            /** @var GoalRequirement $requirement */
            $label = $requirement->skill->name ?? $requirement->custom_skill_name ?? $requirement->capability_key;
            $skipReason = trim((string) $requirement->skip_reason);
            $learnerEvidence = $requirement->skill_id !== null
                ? trim((string) ($evidenceBySkillId[$requirement->skill_id] ?? ''))
                : '';
            $evidence = $skipReason !== ''
                ? $skipReason
                : ($learnerEvidence !== '' ? $learnerEvidence : $requirement->reason);

            $items[] = [
                'label' => $label,
                'evidence' => $evidence,
            ];
        }

        return $items;
    }

    /**
     * @param  Collection<int, LearningStep>  $steps
     */
    private function progressPercent(Collection $steps, int $completedCount, bool $isComplete): int
    {
        if ($isComplete) {
            return 100;
        }

        $required = $steps->filter(fn (LearningStep $step): bool => ! (bool) $step->is_optional);
        if ($required->isNotEmpty()) {
            $doneRequired = $required
                ->filter(fn (LearningStep $step): bool => self::stepStatus($step->status) !== StepStatus::Pending)
                ->count();

            return (int) round(($doneRequired / $required->count()) * 100);
        }

        if ($steps->isEmpty()) {
            return 0;
        }

        return (int) round(($completedCount / $steps->count()) * 100);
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
