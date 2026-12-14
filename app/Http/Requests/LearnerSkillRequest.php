<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\LearnerSkill;
use App\Support\CurrentLearner;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Adds a catalog skill to the profile, or corrects one of the learner's skills.
 */
final class LearnerSkillRequest extends FormRequest
{
    protected $redirectRoute = 'profile.show';

    private ?LearnerSkill $learnerSkill = null;

    /**
     * Resolves the updated skill inside the current learner's scope, before
     * validation, so another learner's id is a 404 whatever the input is.
     */
    public function authorize(CurrentLearner $currentLearner): bool
    {
        $id = $this->route('learnerSkill');
        if ($id !== null) {
            $this->learnerSkill = $currentLearner->require()->skills()->findOrFail((int) $id);
        }

        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $rules = [
            'intent' => ['required', Rule::enum(SkillIntent::class)],
            'level' => ['required', Rule::enum(SkillLevel::class)],
            'evidence_note' => ['nullable', 'string', 'max:5000'],
        ];

        if ($this->learnerSkill === null) {
            $rules['skill_id'] = ['required', 'integer', Rule::exists('skills', 'id')->where('is_catalog', true)];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['skill_id' => 'skill', 'evidence_note' => 'evidence'];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $row = $this->learnerSkill;
            $intent = SkillIntent::tryFrom($this->string('intent')->toString());
            if ($row === null || $intent === null || $intent->value === $row->getRawOriginal('intent')) {
                return;
            }

            $same = LearnerSkill::query()
                ->where('learner_id', $row->learner_id)
                ->where('skill_id', $row->skill_id)
                ->where('custom_name', $row->custom_name)
                ->where('intent', $intent->value);

            if ($same->exists()) {
                $validator->errors()->add('intent', "Your profile already lists {$row->label()} under \"{$intent->label()}\".");
            }
        }];
    }

    /**
     * The learner's own skill being updated.
     */
    public function learnerSkill(): LearnerSkill
    {
        return $this->learnerSkill ?? abort(404);
    }
}
