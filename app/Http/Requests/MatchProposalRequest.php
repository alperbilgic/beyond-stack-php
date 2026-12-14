<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Skill;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The reviewer matches a proposal to an existing catalog skill.
 */
final class MatchProposalRequest extends FormRequest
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
            'skill_id' => ['required', 'integer', Rule::exists('skills', 'id')->where('is_catalog', true)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['skill_id' => 'catalog skill'];
    }

    public function skill(): Skill
    {
        return Skill::query()->findOrFail((int) $this->validated('skill_id'));
    }
}
