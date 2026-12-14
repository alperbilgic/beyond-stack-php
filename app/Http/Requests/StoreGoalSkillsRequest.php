<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A goal chosen from the catalog needs at least one skill to learn; skills the
 * learner already knows are optional.
 */
final class StoreGoalSkillsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $catalogSkill = Rule::exists('skills', 'id')->where('is_catalog', true);

        return [
            'target_skill_ids' => ['required', 'array'],
            'target_skill_ids.*' => ['integer', $catalogSkill],
            'known_skill_ids' => ['sometimes', 'array'],
            'known_skill_ids.*' => ['integer', $catalogSkill],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'target_skill_ids.required' => 'Mark at least one skill as "I want to learn this".',
        ];
    }

    /**
     * @return list<int>
     */
    public function targetSkillIds(): array
    {
        return $this->ids('target_skill_ids');
    }

    /**
     * @return list<int>
     */
    public function knownSkillIds(): array
    {
        return $this->ids('known_skill_ids');
    }

    /**
     * @return list<int>
     */
    private function ids(string $field): array
    {
        return array_values(array_map('intval', (array) $this->validated($field, [])));
    }
}
