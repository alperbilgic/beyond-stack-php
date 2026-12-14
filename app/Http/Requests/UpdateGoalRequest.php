<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Goal;
use App\Support\CurrentLearner;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates a change to a goal's outcome and scope notes.
 */
final class UpdateGoalRequest extends FormRequest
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
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'outcome' => ['required', 'string', 'max:500'],
            'scope_notes' => ['nullable', 'string', 'max:2000'],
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
        return $this->string('outcome')->trim()->toString();
    }

    public function scopeNotes(): ?string
    {
        $notes = $this->validated('scope_notes');

        return is_string($notes) ? $notes : null;
    }
}
