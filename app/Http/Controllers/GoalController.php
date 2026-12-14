<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\GapStatus;
use App\Enums\InterpretationMode;
use App\Enums\RequirementSource;
use App\Http\Requests\DescribeGoalRequest;
use App\Http\Requests\StoreGoalSkillsRequest;
use App\Http\Requests\UpdateOutcomeRequest;
use App\Models\Goal;
use App\Models\Skill;
use App\Services\Capabilities\CapabilityLibrary;
use App\Services\Catalog\SkillMatcher;
use App\Services\Goals\GoalService;
use App\Support\CurrentLearner;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

/**
 * Goal entry (catalog picker or free text) and the editable outcome.
 */
final class GoalController extends Controller
{
    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly GoalService $goals,
        private readonly CapabilityLibrary $capabilities,
        private readonly SkillMatcher $matcher,
    ) {}

    public function create(): View
    {
        return view('goals.create', ['skills' => $this->catalog()]);
    }

    public function storeSkills(StoreGoalSkillsRequest $request): RedirectResponse
    {
        $goal = $this->goals->createFromSkills(
            $this->currentLearner->require(),
            $request->targetSkillIds(),
            $request->knownSkillIds(),
        );

        return redirect()->route('goals.outcome', $goal);
    }

    public function storeDescription(DescribeGoalRequest $request): RedirectResponse
    {
        $goal = $this->goals->createFromDescription($this->currentLearner->require(), $request->description());

        // A learner who already wrote the outcome goes straight to the gap preview.
        $route = $this->isConcrete($goal) && Route::has('gap.show') ? 'gap.show' : 'goals.outcome';

        return redirect()->route($route, $goal);
    }

    public function outcome(int $goal): View
    {
        /** @var Goal $goalModel */
        $goalModel = $this->currentLearner->require()->goals()->findOrFail($goal);
        $targets = $goalModel->requirements()
            ->where('source', RequirementSource::Target)
            ->with('skill')
            ->orderBy('id')
            ->get();
        // The manual route: the LLM was unavailable or proposed no outcome.
        $canPickSkills = $goalModel->fallback_reason !== null || $goalModel->agreed_outcome === null;

        return view('goals.outcome', [
            'goal' => $goalModel,
            'selectedSkills' => $targets,
            'isUnavailable' => $goalModel->fallback_reason !== null,
            'isBasicSuggestion' => $this->isBasicSuggestion($goalModel),
            'canPickSkills' => $canPickSkills,
            'skills' => $canPickSkills ? $this->catalog() : new Collection,
        ]);
    }

    public function updateOutcome(UpdateOutcomeRequest $request): RedirectResponse
    {
        $goal = $request->goal();

        $goal->getConnection()->transaction(function () use ($request, $goal): void {
            $this->goals->updateOutcome($goal, $request->outcome(), $request->scopeNotes());

            $skillIds = $request->targetSkillIds();
            if ($skillIds !== null) {
                $this->syncTargetSkills($goal, $skillIds);
            }
        });

        if (Route::has('gap.show')) {
            return redirect()->route('gap.show', $goal);
        }

        return redirect()->route('goals.outcome', $goal)->with('status', 'Outcome saved');
    }

    /**
     * Makes the goal's catalog targets match the picker. Rows derived from the
     * outcome and private proposal targets are left alone.
     *
     * @param  list<int>  $skillIds
     */
    private function syncTargetSkills(Goal $goal, array $skillIds): void
    {
        $goal->requirements()
            ->where('source', RequirementSource::Target)
            ->whereNotNull('skill_id')
            ->whereNull('skill_proposal_id')
            ->whereNotIn('skill_id', $skillIds)
            ->delete();

        $presentKeys = $goal->requirements()->pluck('capability_key')->all();
        $presentIds = $goal->requirements()->where('source', RequirementSource::Target)->pluck('skill_id')->all();

        foreach (Skill::query()->whereIn('id', $skillIds)->orderBy('id')->get() as $skill) {
            $capability = $this->capabilities->genericFor($skill->name);

            if (in_array($capability->key, $presentKeys, true) || in_array($skill->id, $presentIds, true)) {
                continue;
            }

            $goal->requirements()->create([
                'skill_id' => $skill->id,
                'capability_key' => $capability->key,
                'source' => RequirementSource::Target,
                'required_level' => $capability->requiredLevel,
                'reason' => $capability->reason,
                'gap_status' => GapStatus::NeedsPractice,
                'is_essential' => $capability->essential,
            ]);
        }
    }

    private function isConcrete(Goal $goal): bool
    {
        return $goal->agreed_outcome !== null
            && ($goal->agreed_outcome === trim($goal->raw_input)
                || $this->capabilities->isConcreteOutcome($goal->raw_input));
    }

    /**
     * True while the outcome on screen is still the capability library's
     * suggestion, not text the learner wrote.
     */
    private function isBasicSuggestion(Goal $goal): bool
    {
        if (self::interpretationMode($goal->interpretation_mode) !== InterpretationMode::Basic
            || $goal->agreed_outcome === trim($goal->raw_input)) {
            return false;
        }

        $names = array_map(
            static fn (Skill $skill): string => $skill->name,
            $this->matcher->findInText($goal->raw_input),
        );

        return $goal->agreed_outcome === $this->capabilities->suggestOutcomeForSkills($names);
    }

    private static function interpretationMode(mixed $value): ?InterpretationMode
    {
        return $value instanceof InterpretationMode ? $value : InterpretationMode::tryFrom((string) $value);
    }

    /**
     * @return Collection<int, Skill>
     */
    private function catalog(): Collection
    {
        return Skill::query()->where('is_catalog', true)->orderBy('name')->get();
    }
}
