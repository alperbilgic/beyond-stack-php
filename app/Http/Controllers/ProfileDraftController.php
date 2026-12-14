<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Data\CvDraftSkill;
use App\Data\CvExtractionResult;
use App\Enums\SkillIntent;
use App\Http\Requests\UpdateDraftRequest;
use App\Models\Learner;
use App\Models\Skill;
use App\Services\Catalog\SkillMatcher;
use App\Services\Profile\CvDraftService;
use App\Services\Profile\ProfileService;
use App\Support\CurrentLearner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Reviews the CV draft. The draft belongs to the learner who imported it, and
 * each stored version has its own token so a stale form cannot change it.
 */
final class ProfileDraftController extends Controller
{
    private const OWNER_KEY = 'cv_draft_owner';

    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly CvDraftService $drafts,
        private readonly SkillMatcher $matcher,
    ) {}

    /**
     * Binds the draft just stored to a learner.
     *
     * @param  ?string  $summary  the experience notes as the learner last edited them
     */
    public static function claim(Learner $learner, ?string $summary = null): void
    {
        session()->put(self::OWNER_KEY, [
            'learner' => $learner->id,
            'token' => Str::random(20),
            'summary' => $summary,
        ]);
    }

    public function show(): View|RedirectResponse
    {
        $learner = $this->currentLearner->require();
        $draft = $this->draftFor($learner);
        if ($draft === null) {
            return $this->noDraft();
        }

        $catalog = Skill::query()->where('is_catalog', true)->orderBy('name')->pluck('name', 'id');

        return view('profile.draft', [
            'rows' => array_map(fn (CvDraftSkill $skill): array => $this->row($skill, $catalog->all()), $draft->skills),
            'catalogNames' => $catalog->values(),
            'usedFallback' => $draft->usedFallback,
            'summary' => $this->summary($learner, $draft),
            'token' => (string) session(self::OWNER_KEY.'.token'),
        ]);
    }

    public function update(UpdateDraftRequest $request): RedirectResponse
    {
        $learner = $this->currentLearner->require();
        $draft = $this->draftFor($learner);
        if ($draft === null) {
            return $this->noDraft();
        }
        if ($this->isStale($request)) {
            return $this->stale();
        }

        $summary = $this->submittedSummary($request, $learner, $draft);
        $this->drafts->store($request->revise($draft, $this->matcher, confirming: false));
        self::claim($learner, $summary);

        return redirect()->route('profile.draft')->with('status', 'Corrections saved.');
    }

    public function confirm(UpdateDraftRequest $request, ProfileService $profiles): RedirectResponse
    {
        $learner = $this->currentLearner->require();
        $draft = $this->draftFor($learner);
        if ($draft === null) {
            return $this->noDraft();
        }
        if ($this->isStale($request)) {
            return $this->stale();
        }

        $summary = $this->submittedSummary($request, $learner, $draft);
        $profiles->confirmDraft(
            $learner,
            $request->revise($draft, $this->matcher, confirming: true),
            $summary === '' ? null : $summary,
        );
        session()->forget(self::OWNER_KEY);

        return redirect()
            ->route(Route::has('goals.create') ? 'goals.create' : 'profile.show')
            ->with('status', 'Profile saved.');
    }

    private function draftFor(Learner $learner): ?CvExtractionResult
    {
        return session(self::OWNER_KEY.'.learner') === $learner->id ? $this->drafts->current() : null;
    }

    private function isStale(UpdateDraftRequest $request): bool
    {
        return $request->validated('draft_token') !== session(self::OWNER_KEY.'.token');
    }

    private function noDraft(): RedirectResponse
    {
        return redirect()->route('profile.import')->with('status', 'There is no CV draft for this learner. Import a CV first.');
    }

    private function stale(): RedirectResponse
    {
        return redirect()->route('profile.draft')->with('status', 'The draft changed since that page was opened. Review it again.');
    }

    /**
     * The edited notes, else the CV's notes, else the summary already saved.
     */
    private function summary(Learner $learner, CvExtractionResult $draft): string
    {
        $edited = session(self::OWNER_KEY.'.summary');
        if (is_string($edited)) {
            return $edited;
        }

        return $draft->experienceNotes !== []
            ? implode("\n", $draft->experienceNotes)
            : (string) $learner->experience_summary;
    }

    private function submittedSummary(UpdateDraftRequest $request, Learner $learner, CvExtractionResult $draft): string
    {
        return $request->has('experience_summary')
            ? (string) $request->validated('experience_summary')
            : $this->summary($learner, $draft);
    }

    /**
     * @param  array<int|string, mixed>  $catalog  names keyed by id
     * @return array{name: string, inCatalog: bool, level: string, evidence: ?string, isTarget: bool}
     */
    private function row(CvDraftSkill $skill, array $catalog): array
    {
        [$skillId, $name] = $skill->skillId !== null && isset($catalog[$skill->skillId])
            ? [$skill->skillId, (string) $catalog[$skill->skillId]]
            : UpdateDraftRequest::resolve($this->matcher, $skill->name);

        return [
            'name' => $name,
            'inCatalog' => $skillId !== null,
            'level' => $skill->suggestedLevel->value,
            'evidence' => $skill->evidence,
            'isTarget' => $skill->intent === SkillIntent::Target,
        ];
    }
}
