<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the learner's optional daily time budget in minutes (1–480, or empty for full pace).
 */
final class UpdateBudgetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'daily_budget_minutes' => ['nullable', 'integer', 'min:1', 'max:480'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'daily_budget_minutes.integer' => 'Daily budget must be a whole number of minutes.',
            'daily_budget_minutes.min' => 'Daily budget must be at least 1 minute, or leave it blank for full pace.',
            'daily_budget_minutes.max' => 'Daily budget cannot exceed 480 minutes.',
        ];
    }

    public function dailyBudgetMinutes(): ?int
    {
        $value = $this->validated('daily_budget_minutes');

        return $value === null ? null : (int) $value;
    }
}
