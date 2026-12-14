<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Goal;
use App\Support\CurrentLearner;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A narrower outcome after an essential requirement was excluded.
 */
final class NarrowOutcomeRequest extends FormRequest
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

    protected function getRedirectUrl(): string
    {
        return route('gap.show', $this->goal());
    }
}
