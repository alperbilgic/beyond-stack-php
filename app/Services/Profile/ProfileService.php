<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Data\CvExtractionResult;
use App\Data\LearnerContext;
use App\Data\LearnerSkillSnapshot;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\Skill;

final class ProfileService
{
    public function __construct(private readonly CvDraftService $drafts) {}

    public function confirmDraft(Learner $l, CvExtractionResult $draft, ?string $experienceSummary): void
    {
        $l->getConnection()->transaction(function () use ($l, $draft, $experienceSummary): void {
            $l->newQuery()->whereKey($l->getKey())->update(['experience_summary' => $experienceSummary]);

            foreach ($draft->skills as $skill) {
                $this->persistSkill($l, $skill->skillId, $skill->name, $skill->intent, $skill->suggestedLevel, $skill->evidence);
            }
        });

        $l->experience_summary = $experienceSummary;
        $l->syncOriginalAttribute('experience_summary');
        $this->drafts->discard();
    }

    public function setSkill(Learner $l, Skill $s, SkillIntent $i, SkillLevel $lvl, ?string $evidence): LearnerSkill
    {
        return $l->getConnection()->transaction(
            fn (): LearnerSkill => $this->persistSkill($l, $s->id, $s->name, $i, $lvl, $evidence),
        );
    }

    /** Adds a skill. Adding one already listed without evidence keeps its evidence. */
    public function addSkill(Learner $l, Skill $s, SkillIntent $i, SkillLevel $lvl, ?string $evidence): LearnerSkill
    {
        $evidence ??= $l->skills()->where('skill_id', $s->id)->where('intent', $i->value)->first()?->evidence_note;

        return $this->setSkill($l, $s, $i, $lvl, $evidence);
    }

    public function updateSkill(LearnerSkill $ls, SkillIntent $i, SkillLevel $lvl, ?string $evidence): void
    {
        $ls->update(['intent' => $i->value, 'level' => $lvl->value, 'evidence_note' => $evidence]);
    }

    /** Whether the learner has another entry for the same skill under this intent. */
    public function listsElsewhere(LearnerSkill $ls, SkillIntent $i): bool
    {
        return LearnerSkill::query()
            ->whereKeyNot($ls->id)
            ->where('learner_id', $ls->learner_id)
            ->where('skill_id', $ls->skill_id)
            ->where('custom_name', $ls->custom_name)
            ->where('intent', $i->value)
            ->exists();
    }

    public function removeSkill(LearnerSkill $ls): void
    {
        $ls->delete();
    }

    public function context(Learner $l): LearnerContext
    {
        $skills = $l->skills()->with('skill')->orderBy('id')->get()
            ->map(static fn (LearnerSkill $skill): LearnerSkillSnapshot => new LearnerSkillSnapshot(
                $skill->skill_id,
                $skill->label(),
                self::level($skill->level),
                self::intent($skill->intent),
                $skill->evidence_note,
            ))
            ->all();

        return new LearnerContext($l->id, $l->display_name, $l->experience_summary, $skills);
    }

    private function persistSkill(Learner $learner, ?int $skillId, string $name, SkillIntent $intent, SkillLevel $level, ?string $evidence): LearnerSkill
    {
        $identity = ['skill_id' => $skillId, 'intent' => $intent->value];
        if ($skillId === null) {
            $identity['custom_name'] = $name;
        }

        $attributes = [
            'custom_name' => $skillId === null ? $name : null,
            'level' => $level->value,
            'evidence_note' => $evidence,
        ];
        $existing = $learner->skills()->where($identity);

        // Write first to serialize overlapping saves on SQLite even when no row matches yet.
        if ($existing->update($attributes) > 0) {
            return $existing->orderBy('id')->firstOrFail();
        }

        return $learner->skills()->create($identity + $attributes);
    }

    // Larastan infers the backing strings from the migration before Eloquent applies the casts.
    private static function level(mixed $value): SkillLevel
    {
        return $value instanceof SkillLevel ? $value : SkillLevel::from((string) $value);
    }

    private static function intent(mixed $value): SkillIntent
    {
        return $value instanceof SkillIntent ? $value : SkillIntent::from((string) $value);
    }
}
