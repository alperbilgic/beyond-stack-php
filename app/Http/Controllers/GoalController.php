<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\InterpretationMode;
use App\Enums\RequirementSource;
use App\Enums\SkillIntent;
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
    private const UNAVAILABLE = 'The AI assistant is unavailable. Your text is kept: write the outcome and choose the skills yourself.';

    private const ESTABLISHED = 'This goal is already under way, so its outcome cannot be changed here.';

    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly GoalService $goals,
        private readonly CapabilityLibrary $capabilities,
        private readonly SkillMatcher $matcher,
    ) {}

    public function create(): View
    {
        return view('goals.create', ['skills' => $this->catalog()] + $this->profileSelection());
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
        ['goal' => $goal, 'isConcrete' => $isConcrete] = $this->goals->describe(
            $this->currentLearner->require(),
            $request->description(),
        );

        // A learner who already wrote the outcome goes straight to the gap preview.
        if (! $isConcrete || ! Route::has('gap.show')) {
            return redirect()->route('goals.outcome', $goal);
        }

        $redirect = redirect()->route('gap.show', $goal);

        // The outcome page is skipped, so the fallback is announced here (D16).
        return $goal->fallback_reason === null
            ? $redirect
            : $redirect->with('status', self::UNAVAILABLE.' Do that at '.route('goals.outcome', $goal, false));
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
        $isEditable = $this->goals->isEditable($goalModel);
        // The manual route: the LLM was unavailable or proposed no outcome.
        $canPickSkills = $isEditable
            && ($goalModel->fallback_reason !== null || $goalModel->agreed_outcome === null);

        return view('goals.outcome', [
            'goal' => $goalModel,
            'selectedSkills' => $targets,
            'isEditable' => $isEditable,
            'hasPath' => $goalModel->paths()->exists(),
            'unavailableNotice' => $isEditable && $goalModel->fallback_reason !== null ? self::UNAVAILABLE : null,
            'isBasicSuggestion' => $this->isBasicSuggestion($goalModel),
            'canPickSkills' => $canPickSkills,
            'skills' => $canPickSkills ? $this->catalog() : new Collection,
        ]);
    }

    public function updateOutcome(UpdateOutcomeRequest $request): RedirectResponse
    {
        $goal = $request->goal();

        $isSaved = $this->goals->saveDraft(
            $goal,
            $request->outcome(),
            $request->scopeNotes(),
            $request->targetSkillIds(),
        );

        if (! $isSaved) {
            $route = Route::has('goals.edit') ? 'goals.edit' : 'goals.outcome';

            return redirect()->route($route, $goal)->with('status', self::ESTABLISHED);
        }

        if (Route::has('gap.show')) {
            return redirect()->route('gap.show', $goal);
        }

        return redirect()->route('goals.outcome', $goal)->with('status', 'Outcome saved');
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
     * The current learner's saved catalog skills, which the picker pre-checks
     * by intent and badges. Custom skills have no catalog row to check.
     *
     * @return array{profileKnownSkillIds: list<int>, profileTargetSkillIds: list<int>, profileSkillIds: list<int>}
     */
    private function profileSelection(): array
    {
        $saved = $this->currentLearner->require()->skills()->whereNotNull('skill_id')->get();
        $ids = static fn (SkillIntent $intent): array => array_values(
            $saved->where('intent', $intent)->pluck('skill_id')->map(static fn (mixed $id): int => (int) $id)->all(),
        );
        $known = $ids(SkillIntent::Known);
        $target = $ids(SkillIntent::Target);

        return [
            'profileKnownSkillIds' => $known,
            'profileTargetSkillIds' => $target,
            'profileSkillIds' => array_values(array_unique([...$known, ...$target])),
        ];
    }

    /**
     * @return Collection<int, Skill>
     */
    private function catalog(): Collection
    {
        return Skill::query()->where('is_catalog', true)->orderBy('name')->get();
    }
}
