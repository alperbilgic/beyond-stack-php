<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\SkillIntent;
use App\Models\Goal;
use App\Support\CurrentLearner;
use Closure;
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
            // Rejects whatever goalId() does not read, so a goal is never dropped silently.
            'goal_id' => ['nullable', function (string $attribute, mixed $value, Closure $fail): void {
                if (self::goalId($value) === null) {
                    $fail('The selected goal is invalid.');
                }
            }],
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
        $id = self::goalId($this->input('goal_id'));
        if ($id === null) {
            return null;
        }

        return $this->goal ??= app(CurrentLearner::class)->require()
            ->goals()
            ->findOrFail($id);
    }

    public function skillName(): string
    {
        return $this->string('name')->toString();
    }

    public function intent(): SkillIntent
    {
        return SkillIntent::from($this->string('intent')->toString());
    }

    /**
     * The id in the one accepted format, the same as the route ids: a positive
     * whole number without a sign, of at most 18 digits.
     */
    private static function goalId(mixed $value): ?int
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        return preg_match('/\A[1-9][0-9]{0,17}\z/', (string) $value) === 1 ? (int) $value : null;
    }
}
