<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\LearnerSkill;
use App\Services\Profile\ProfileService;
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

    /**
     * Runs before validation, so another learner's skill is a 404 whatever the
     * input is, also when cached routes skip the scoped Route::bind.
     */
    public function authorize(CurrentLearner $currentLearner): bool
    {
        $skill = $this->learnerSkill();
        abort_unless($skill === null || $skill->learner_id === $currentLearner->require()->id, 404);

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

        if ($this->learnerSkill() === null) {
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
    public function after(ProfileService $profiles): array
    {
        return [function (Validator $validator) use ($profiles): void {
            $row = $this->learnerSkill();
            $input = $this->input('intent');
            $intent = is_string($input) ? SkillIntent::tryFrom($input) : null;
            if ($row === null || $intent === null || $intent->value === $row->getRawOriginal('intent')) {
                return;
            }

            if ($profiles->listsElsewhere($row, $intent)) {
                $validator->errors()->add('intent', "Your profile already lists {$row->label()} under \"{$intent->label()}\".");
            }
        }];
    }

    public function intent(): SkillIntent
    {
        return SkillIntent::from($this->string('intent')->toString());
    }

    public function level(): SkillLevel
    {
        return SkillLevel::from($this->string('level')->toString());
    }

    public function evidence(): ?string
    {
        $note = $this->validated('evidence_note');

        return $note === null ? null : (string) $note;
    }

    /** The bound skill being updated, or null when one is being added. */
    private function learnerSkill(): ?LearnerSkill
    {
        $skill = $this->route('learnerSkill');

        return $skill instanceof LearnerSkill ? $skill : null;
    }
}
