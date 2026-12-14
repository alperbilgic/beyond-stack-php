<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Goal;
use App\Support\CurrentLearner;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateOutcomeRequest extends FormRequest
{
    private ?Goal $goal = null;

    /**
     * Resolves the goal before validation, so another learner's id is a 404
     * even when the submitted fields are invalid.
     */
    public function authorize(): bool
    {
        $this->goal();

        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'outcome' => ['required', 'string', 'max:500'],
            'scope_notes' => ['nullable', 'string', 'max:2000'],
            'choose_skills' => ['sometimes', 'boolean'],
            'target_skill_ids' => ['sometimes', 'array'],
            'target_skill_ids.*' => ['integer', Rule::exists('skills', 'id')->where('is_catalog', true)],
        ];
    }

    /**
     * The requested goal, resolved inside the current learner's scope.
     */
    public function goal(): Goal
    {
        return $this->goal ??= app(CurrentLearner::class)->require()
            ->goals()
            ->findOrFail((int) $this->route('goal'));
    }

    public function outcome(): string
    {
        return $this->string('outcome')->toString();
    }

    public function scopeNotes(): ?string
    {
        $notes = $this->validated('scope_notes');

        return is_string($notes) ? $notes : null;
    }

    /**
     * The picked skills, or null when the page offered no skill picker. An
     * empty list means the learner unticked every skill.
     *
     * @return list<int>|null
     */
    public function targetSkillIds(): ?array
    {
        if (! $this->boolean('choose_skills')) {
            return null;
        }

        return array_values(array_map('intval', (array) $this->validated('target_skill_ids', [])));
    }
}
