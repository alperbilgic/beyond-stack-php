<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Http\Requests\LearnerSkillRequest;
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
        $learner = $this->currentLearner->require();
        $skill = Skill::query()->findOrFail($request->integer('skill_id'));
        $intent = SkillIntent::from($request->string('intent')->toString());
        $evidence = $request->validated('evidence_note')
            // Adding a skill that is already listed must not erase its evidence.
            ?? $learner->skills()->where('skill_id', $skill->id)->where('intent', $intent->value)->value('evidence_note');

        $this->profiles->setSkill(
            $learner,
            $skill,
            $intent,
            SkillLevel::from($request->string('level')->toString()),
            $evidence === null ? null : (string) $evidence,
        );

        return redirect()->route('profile.show')->with('status', "Saved {$skill->name}.");
    }

    public function update(LearnerSkillRequest $request): RedirectResponse
    {
        $learnerSkill = $request->learnerSkill();
        // validated() holds only the fields sent, so an absent evidence note is kept.
        $learnerSkill->update($request->validated());

        return redirect()->route('profile.show')->with('status', "Updated {$learnerSkill->label()}.");
    }

    public function destroy(int $learnerSkill): RedirectResponse
    {
        $skill = $this->currentLearner->require()->skills()->findOrFail($learnerSkill);
        $label = $skill->label();
        $this->profiles->removeSkill($skill);

        return redirect()->route('profile.show')->with('status', "Removed {$label}.");
    }
}
