<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\SkillProposal;
use App\Support\CurrentLearner;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A new name for one of the learner's proposed skills.
 */
final class RenameProposalRequest extends FormRequest
{
    protected $redirectRoute = 'proposals.index';

    private ?SkillProposal $proposal = null;

    /**
     * Resolves the proposal before validation, so another learner's id is a
     * 404 even when the submitted fields are invalid.
     */
    public function authorize(): bool
    {
        $this->proposal();

        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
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
     * The requested proposal, resolved inside the current learner's scope.
     */
    public function proposal(): SkillProposal
    {
        return $this->proposal ??= app(CurrentLearner::class)->require()
            ->proposals()
            ->findOrFail((int) $this->route('proposal'));
    }

    public function skillName(): string
    {
        return $this->string('name')->toString();
    }
}
