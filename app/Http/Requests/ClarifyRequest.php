<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Support\CurrentLearner;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The learner's answer to a clarifying question: yes, no, or skip.
 */
final class ClarifyRequest extends FormRequest
{
    public const YES = 'yes';

    public const NO = 'no';

    public const SKIP = 'skip';

    private ?Goal $goal = null;

    private ?GoalRequirement $requirement = null;

    /**
     * Resolves the goal and the requirement before validation, so another
     * learner's ids are a 404 even when the submitted fields are invalid.
     */
    public function authorize(): bool
    {
        $this->requirement();

        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'answer' => ['required', 'string', Rule::in([self::YES, self::NO, self::SKIP])],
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

    /**
     * The requested requirement, resolved inside the goal.
     */
    public function requirement(): GoalRequirement
    {
        return $this->requirement ??= $this->goal()
            ->requirements()
            ->findOrFail((int) $this->route('requirement'));
    }

    public function answer(): string
    {
        return $this->string('answer')->toString();
    }

    protected function getRedirectUrl(): string
    {
        return route('gap.show', $this->goal());
    }
}
