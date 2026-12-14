<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\SkillIntent;
use App\Models\Goal;
use App\Support\CurrentLearner;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A learner proposes a skill the catalog does not list, for either list.
 */
final class StoreProposalRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:100'],
            'intent' => ['required', Rule::enum(SkillIntent::class)],
            'goal_id' => ['nullable', 'integer'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['name' => 'skill name'];
    }

    /**
     * The goal the target is for, resolved inside the current learner's
     * scope, or null when the form named none.
     */
    public function goal(): ?Goal
    {
        $id = $this->input('goal_id');
        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            return null;
        }

        return $this->goal ??= app(CurrentLearner::class)->require()
            ->goals()
            ->findOrFail((int) $id);
    }

    public function skillName(): string
    {
        return $this->string('name')->toString();
    }

    public function intent(): SkillIntent
    {
        return SkillIntent::from($this->string('intent')->toString());
    }
}
