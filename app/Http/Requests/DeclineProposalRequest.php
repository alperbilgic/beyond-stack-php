<?php

declare(strict_types=1);

namespace App\Http\Requests;

/**
 * The reviewer declines a proposal and says why.
 */
final class DeclineProposalRequest extends ApproveProposalRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }
}
