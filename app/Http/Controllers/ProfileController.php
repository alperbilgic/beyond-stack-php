<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\LearnerSkillRequest;
use App\Models\LearnerSkill;
use App\Models\Skill;
use App\Services\Profile\ProfileService;
use App\Support\CurrentLearner;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * The saved profile: reopen it, add catalog skills, correct or remove entries.
 */
final class ProfileController extends Controller
{
    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly ProfileService $profiles,
    ) {}

    public function show(): View
    {
        $learner = $this->currentLearner->require();

        return view('profile.show', [
            'learner' => $learner,
            'skills' => $learner->skills()->with('skill')->orderBy('id')->get(),
            'catalog' => Skill::query()->where('is_catalog', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(LearnerSkillRequest $request): RedirectResponse
    {
        $skill = Skill::query()->findOrFail($request->integer('skill_id'));

        $this->profiles->addSkill(
            $this->currentLearner->require(),
            $skill,
            $request->intent(),
            $request->level(),
            $request->evidence(),
        );

        return redirect()->route('profile.show')->with('status', "Saved {$skill->name}.");
    }

    public function update(LearnerSkillRequest $request, LearnerSkill $learnerSkill): RedirectResponse
    {
        $this->profiles->updateSkill(
            $learnerSkill,
            $request->intent(),
            $request->level(),
            // An absent evidence field leaves the note as it is; an empty one clears it.
            $request->has('evidence_note') ? $request->evidence() : $learnerSkill->evidence_note,
        );

        return redirect()->route('profile.show')->with('status', "Updated {$learnerSkill->label()}.");
    }

    public function destroy(LearnerSkill $learnerSkill): RedirectResponse
    {
        // The route binding is scoped already. This holds with cached routes too,
        // where Route::bind is not registered and the binding would be global.
        abort_unless($learnerSkill->learner_id === $this->currentLearner->require()->id, 404);

        $label = $learnerSkill->label();
        $this->profiles->removeSkill($learnerSkill);

        return redirect()->route('profile.show')->with('status', "Removed {$label}.");
    }
}
