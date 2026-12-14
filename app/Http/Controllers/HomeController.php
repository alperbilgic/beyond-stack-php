<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\GapStatus;
use App\Enums\PathStatus;
use App\Enums\RequirementSource;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\LearningStep;
use App\Services\Path\ProgressService;
use App\Support\CurrentLearner;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * The dashboard: the current learner's goal, progress and next exercise,
 * with a compact look at their profile.
 */
final class HomeController extends Controller
{
    private const KNOWN_SKILL_LIMIT = 6;

    public function __invoke(CurrentLearner $currentLearner, ProgressService $progress): View
    {
        $learner = $currentLearner->require();
        $goal = $learner->currentGoal();
        $activePath = $goal?->activePath();
        // A finished path is saved as completed (PATH Task 2) and stays on the
        // dashboard. It can still hold pending optional exercises.
        $completedPath = $activePath === null
            ? $goal?->paths()->where('status', PathStatus::Completed)->latest('id')->first()
            : null;
        $path = $activePath ?? $completedPath;

        // The same steps and summary the path page shows.
        $steps = $path === null ? new Collection : $progress->currentSteps($path);
        $summary = $path === null ? null : $progress->summary($path);
        $pathCompleted = $completedPath !== null || ($summary !== null && $summary->isComplete);

        // The bar counts required exercises; a path of only optional ones counts them all.
        $required = $steps->reject(fn (LearningStep $step): bool => (bool) $step->is_optional);
        $counted = $required->isNotEmpty() ? $required : $steps;

        return view('home', [
            'learner' => $learner,
            'skillCount' => $learner->skills()->count(),
            'goal' => $goal,
            'path' => $path,
            'pathCompleted' => $pathCompleted,
            // Only an active, unfinished path has a next exercise.
            'nextStep' => $pathCompleted ? null : $steps->firstWhere('id', $summary?->nextStepId),
            'openOptionalSteps' => $steps->where('is_optional', true)->where('status', StepStatus::Pending)->count(),
            'progressSummary' => $summary,
            'progressTotal' => $counted->count(),
            'progressCompleted' => $counted->whereIn('id', $summary === null ? [] : $summary->completedStepIds)->count(),
            'targetSkillLabels' => $goal === null ? [] : $this->targetSkillLabels($goal),
            'topKnownSkillLabels' => $this->topKnownSkillLabels($learner),
        ]);
    }

    /**
     * The skills the learner asked to learn. A described goal has none, so the
     * skills its outcome requires stand in. Scoped-out requirements are left out.
     *
     * @return list<string>
     */
    private function targetSkillLabels(Goal $goal): array
    {
        $labelsFrom = fn (RequirementSource $source): array => array_values($goal->requirements()
            ->with('skill')
            ->where('source', $source)
            ->where('gap_status', '!=', GapStatus::Excluded)
            ->orderBy('id')
            ->get()
            ->map(fn (GoalRequirement $requirement): string => (string) ($requirement->skill->name ?? $requirement->custom_skill_name))
            ->filter()
            ->unique()
            ->all());

        $targets = $labelsFrom(RequirementSource::Target);

        return $targets !== [] ? $targets : $labelsFrom(RequirementSource::Outcome);
    }

    /**
     * The strongest skills the learner says they know, then by name.
     *
     * @return list<string>
     */
    private function topKnownSkillLabels(Learner $learner): array
    {
        return array_values($learner->skills()->with('skill')->where('intent', SkillIntent::Known)->get()
            ->sort(fn (LearnerSkill $a, LearnerSkill $b): int => [self::rank($b), mb_strtolower($a->label())]
                <=> [self::rank($a), mb_strtolower($b->label())])
            ->map(fn (LearnerSkill $skill): string => $skill->label())
            ->unique()
            ->take(self::KNOWN_SKILL_LIMIT)
            ->all());
    }

    private static function rank(LearnerSkill $skill): int
    {
        $level = $skill->getAttribute('level');

        return ($level instanceof SkillLevel ? $level : SkillLevel::from((string) $level))->rank();
    }
}
