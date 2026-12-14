<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\SkillLevel;
use App\Models\Goal;
use App\Models\Skill;
use App\Support\CurrentLearner;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * "I already know X": a catalog skill and the level the learner confirms.
 */
final class MarkKnownRequest extends FormRequest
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
            'level' => ['required', Rule::enum(SkillLevel::class)],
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

    public function level(): SkillLevel
    {
        return SkillLevel::from($this->string('level')->toString());
    }

    protected function getRedirectUrl(): string
    {
        return route('gap.show', $this->goal());
    }
}
