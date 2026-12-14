<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A reviewer's decision names the proposal as the queue showed it: its name
 * and review version. ProposalService compares both inside the decision's
 * transaction. The other decisions add their own fields to these.
 */
class ApproveProposalRequest extends FormRequest
{
    protected $redirectRoute = 'review.index';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'proposed_name' => ['required', 'string'],
            'review_version' => ['required', 'integer', 'min:0'],
        ];
    }

    public function shownName(): string
    {
        return $this->string('proposed_name')->toString();
    }

    public function shownVersion(): int
    {
        return $this->integer('review_version');
    }
}
