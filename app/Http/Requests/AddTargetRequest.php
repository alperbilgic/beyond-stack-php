<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Goal;
use App\Models\Skill;
use App\Support\CurrentLearner;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * "I also want to learn Y": a catalog skill to add to the goal.
 */
final class AddTargetRequest extends FormRequest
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
            'skill_id' => ['required', 'integer', Rule::exists('skills', 'id')->where('is_catalog', true)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['skill_id' => 'skill'];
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

    public function skill(): Skill
    {
        return Skill::query()->findOrFail((int) $this->validated('skill_id'));
    }

    protected function getRedirectUrl(): string
    {
        return route('gap.show', $this->goal());
    }
}
