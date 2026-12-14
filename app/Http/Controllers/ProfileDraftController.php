<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Data\CvDraftSkill;
use App\Enums\SkillIntent;
use App\Http\Requests\UpdateDraftRequest;
use App\Models\Skill;
use App\Services\Profile\CvDraftService;
use App\Services\Profile\ProfileService;
use App\Support\CurrentLearner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

/**
 * Reviews the CV draft of the learner who imported it.
 */
final class ProfileDraftController extends Controller
{
    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly CvDraftService $drafts,
    ) {}

    public function show(): View|RedirectResponse
    {
        $learner = $this->currentLearner->require();
        $draft = $this->drafts->currentFor($learner);
        if ($draft === null) {
            return redirect()->route('profile.import')->with('status', 'There is no CV draft for this learner. Import a CV first.');
        }

        return view('profile.draft', [
            'rows' => array_map($this->row(...), $draft->skills),
            'catalogNames' => Skill::query()->where('is_catalog', true)->orderBy('name')->pluck('name'),
            'usedFallback' => $draft->usedFallback,
            'summary' => $this->drafts->summaryFor($learner, $draft),
            'token' => $this->drafts->token(),
        ]);
    }

    public function update(UpdateDraftRequest $request): RedirectResponse
    {
        $learner = $this->currentLearner->require();
        // UpdateDraftRequest has already turned away a learner without this draft.
        $draft = $this->drafts->currentFor($learner) ?? abort(404);

        $summary = $request->summary() ?? $this->drafts->summaryFor($learner, $draft);
        $this->drafts->storeFor($learner, $this->drafts->revise($draft, $request->rows(), $request->added(), confirming: false), $summary);

        return redirect()->route('profile.draft')->with('status', 'Corrections saved.');
    }

    public function confirm(UpdateDraftRequest $request, ProfileService $profiles): RedirectResponse
    {
        $learner = $this->currentLearner->require();
        $draft = $this->drafts->currentFor($learner) ?? abort(404);

        $summary = $request->summary() ?? $this->drafts->summaryFor($learner, $draft);
        $profiles->confirmDraft(
            $learner,
            $this->drafts->revise($draft, $request->rows(), $request->added(), confirming: true),
            $summary === '' ? null : $summary,
        );

        return redirect()
            ->route(Route::has('goals.create') ? 'goals.create' : 'profile.show')
            ->with('status', 'Profile saved.');
    }

    /**
     * @return array{name: string, inCatalog: bool, level: string, evidence: ?string, isTarget: bool}
     */
    private function row(CvDraftSkill $skill): array
    {
        [$skillId, $name] = $this->drafts->identify($skill->skillId, $skill->name);

        return [
            'name' => $name,
            'inCatalog' => $skillId !== null,
            'level' => $skill->suggestedLevel->value,
            'evidence' => $skill->evidence,
            'isTarget' => $skill->intent === SkillIntent::Target,
        ];
    }
}
