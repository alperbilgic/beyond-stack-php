<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\CvDraftSkill;
use App\Data\CvExtractionResult;
use App\Enums\SkillLevel;
use App\Services\Catalog\SkillMatcher;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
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
     * The draft with the submitted corrections applied. On confirm, a level
     * that was not submitted was never reviewed, so it is saved as Unknown.
     */
    public function revise(CvExtractionResult $draft, SkillMatcher $matcher, bool $confirming): CvExtractionResult
    {
        $skills = [];

        foreach ($draft->skills as $index => $skill) {
            if ($this->boolean("skills.{$index}.remove")) {
                continue;
            }

            $name = $this->validated("skills.{$index}.name");
            [$skillId, $name] = $name === null
                ? [$skill->skillId, $skill->name]
                : self::resolve($matcher, (string) $name);
            $level = SkillLevel::tryFrom((string) $this->validated("skills.{$index}.level"))
                ?? ($confirming ? SkillLevel::Unknown : $skill->suggestedLevel);

            $this->keep($skills, new CvDraftSkill($skillId, $name, $level, $skill->evidence, $skill->intent), false);
        }

        $added = $this->validated('new_skill.name');
        if ($added !== null) {
            [$skillId, $name] = self::resolve($matcher, (string) $added);
            $level = SkillLevel::tryFrom((string) $this->validated('new_skill.level')) ?? SkillLevel::Unknown;

            $this->keep($skills, new CvDraftSkill($skillId, $name, $level, null), true);
        }

        return new CvExtractionResult(array_values($skills), $draft->experienceNotes, $draft->usedFallback, $draft->fallbackReason);
    }

    /**
     * A typed name as a catalog match (id and catalog name) or an unlisted skill.
     *
     * @return array{?int, string}
     */
    public static function resolve(SkillMatcher $matcher, string $name): array
    {
        $name = Str::squish($name);
        $canonical = array_change_key_case(SkillMatcher::ALIASES)[strtolower($name)] ?? $name;
        $match = $matcher->findByName($canonical);

        return $match === null ? [null, $name] : [$match->id, $match->name];
    }

    /**
     * Keeps one entry per skill and intent, because the profile does. An added
     * skill is an explicit choice; between two corrected rows the higher level wins.
     *
     * @param  array<string, CvDraftSkill>  $skills
     */
    private function keep(array &$skills, CvDraftSkill $skill, bool $explicit): void
    {
        $key = ($skill->skillId ?? 'custom:'.$skill->name).'|'.$skill->intent->value;
        $existing = $skills[$key] ?? null;

        if ($existing !== null && ! $explicit && ! $skill->suggestedLevel->meets($existing->suggestedLevel)) {
            return;
        }

        $skills[$key] = new CvDraftSkill(
            $skill->skillId,
            $skill->name,
            $skill->suggestedLevel,
            $skill->evidence ?? $existing?->evidence,
            $skill->intent,
        );
    }
}
