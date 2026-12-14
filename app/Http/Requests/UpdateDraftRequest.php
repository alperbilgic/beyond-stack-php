<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\SkillLevel;
use App\Services\Profile\CvDraftService;
use App\Support\CurrentLearner;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * The draft review form, used both to save corrections and to confirm.
 */
final class UpdateDraftRequest extends FormRequest
{
    protected $redirectRoute = 'profile.draft';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Runs before validation: a form for another learner or an older draft is
     * turned away without flashing any of its fields into the session.
     */
    protected function prepareForValidation(): void
    {
        $drafts = app(CvDraftService::class);

        if ($drafts->currentFor(app(CurrentLearner::class)->require()) === null) {
            throw new HttpResponseException(
                redirect()->route('profile.import')->with('status', 'There is no CV draft for this learner. Import a CV first.'),
            );
        }

        if (! $drafts->isCurrentVersion($this->input('draft_token'))) {
            throw new HttpResponseException(
                redirect()->route('profile.draft')->with('status', 'The draft changed since that page was opened. Review it again.'),
            );
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'draft_token' => ['required', 'string'],
            'skills' => ['nullable', 'array'],
            'skills.*.name' => ['required_unless:skills.*.remove,1', 'nullable', 'string', 'max:255'],
            'skills.*.level' => ['nullable', Rule::enum(SkillLevel::class)],
            'skills.*.remove' => ['nullable', 'boolean'],
            'new_skill.name' => ['nullable', 'string', 'max:255'],
            'new_skill.level' => ['nullable', Rule::enum(SkillLevel::class)],
            'experience_summary' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'skills.*.name' => 'skill name',
            'skills.*.level' => 'level',
            'new_skill.name' => 'new skill name',
            'new_skill.level' => 'new skill level',
            'experience_summary' => 'experience notes',
        ];
    }

    /**
     * The submitted skill rows, keyed by draft index.
     *
     * @return array<int|string, array{name?: ?string, level?: ?string, remove?: mixed}>
     */
    public function rows(): array
    {
        return (array) $this->validated('skills', []);
    }

    /** @return array{name?: ?string, level?: ?string} */
    public function added(): array
    {
        return (array) $this->validated('new_skill', []);
    }

    /** The submitted experience notes, or null when the field was not sent. */
    public function summary(): ?string
    {
        return $this->has('experience_summary') ? (string) $this->validated('experience_summary') : null;
    }
}
