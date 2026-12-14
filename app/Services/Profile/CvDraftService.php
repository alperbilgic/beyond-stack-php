<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Data\CvDraftSkill;
use App\Data\CvExtractionResult;
use App\Enums\SkillLevel;
use App\Models\Learner;
use App\Models\Skill;
use App\Services\Catalog\SkillMatcher;
use App\Services\Llm\LlmClientInterface;
use App\Services\Llm\LlmUnavailableException;
use Illuminate\Support\Str;

/**
 * The CV draft from extraction to confirmation. It lives in the session, bound
 * to the learner who imported it, and each stored version has its own token.
 */
final class CvDraftService
{
    private const SESSION_KEY = 'cv_draft';

    private const OWNER_KEY = 'cv_draft_owner';

    public function __construct(
        private readonly LlmClientInterface $llm,
        private readonly DeterministicCvExtractor $fallback,
        private readonly CvExcerptGuard $guard,
        private readonly SkillMatcher $matcher,
    ) {}

    public function extract(string $text): CvExtractionResult
    {
        $catalog = Skill::query()->where('is_catalog', true)->orderBy('id')->get()
            ->map(static fn (Skill $skill): array => [
                'id' => $skill->id,
                'name' => $skill->name,
                'parent_id' => $skill->parent_id,
            ])
            ->all();

        try {
            $result = $this->llm->extractProfileFromCv($text, $catalog);
        } catch (LlmUnavailableException $e) {
            $result = $this->fallback->extract($text, $e->reason);
        }

        return $this->guard->apply($this->canonical($result), $text);
    }

    /** Catalog matches carry the catalog's name, never the name the model wrote. */
    private function canonical(CvExtractionResult $result): CvExtractionResult
    {
        $skills = array_map(function (CvDraftSkill $skill): CvDraftSkill {
            [$skillId, $name] = $this->identify($skill->skillId, $skill->name);

            return new CvDraftSkill($skillId, $name, $skill->suggestedLevel, $skill->evidence, $skill->intent);
        }, $result->skills);

        return new CvExtractionResult($skills, $result->experienceNotes, $result->usedFallback, $result->fallbackReason);
    }

    public function store(CvExtractionResult $r): void
    {
        session()->put(self::SESSION_KEY, $r->toArray());
        session()->forget(self::OWNER_KEY);
    }

    /**
     * Stores a new version of the learner's draft.
     *
     * @param  ?string  $editedSummary  the experience notes as the learner last edited them
     */
    public function storeFor(Learner $l, CvExtractionResult $r, ?string $editedSummary = null): void
    {
        $this->store($r);
        session()->put(self::OWNER_KEY, [
            'learner' => $l->id,
            'token' => Str::random(20),
            'summary' => $editedSummary,
        ]);
    }

    public function current(): ?CvExtractionResult
    {
        $draft = session(self::SESSION_KEY);

        return is_array($draft) ? CvExtractionResult::fromArray($draft) : null;
    }

    /** The draft, only for the learner who imported it. */
    public function currentFor(Learner $l): ?CvExtractionResult
    {
        return session(self::OWNER_KEY.'.learner') === $l->id ? $this->current() : null;
    }

    public function token(): string
    {
        return (string) session(self::OWNER_KEY.'.token');
    }

    public function isCurrentVersion(mixed $token): bool
    {
        return $this->token() !== '' && $token === $this->token();
    }

    /** The edited notes, else the CV's notes, else the summary already saved. */
    public function summaryFor(Learner $l, CvExtractionResult $draft): string
    {
        $edited = session(self::OWNER_KEY.'.summary');
        if (is_string($edited)) {
            return $edited;
        }

        return $draft->experienceNotes !== []
            ? implode("\n", $draft->experienceNotes)
            : (string) $l->experience_summary;
    }

    public function discard(): void
    {
        session()->forget([self::SESSION_KEY, self::OWNER_KEY]);
    }

    /**
     * A skill as a catalog match (id and catalog name) or an unlisted name.
     *
     * @return array{?int, string}
     */
    public function identify(?int $skillId, string $name): array
    {
        $match = $skillId === null ? null : Skill::query()->find($skillId);
        if ($match === null) {
            $name = Str::squish($name);
            $match = $this->matcher->findByName(array_change_key_case(SkillMatcher::ALIASES)[strtolower($name)] ?? $name);
        }

        return $match === null ? [$skillId, $name] : [$match->id, $match->name];
    }

    /**
     * The draft with the learner's corrections applied. A row whose skill was
     * replaced loses the old match's evidence and suggested level. On confirm,
     * a level that was not submitted was never reviewed, so it is Unknown.
     *
     * @param  array<int|string, array{name?: ?string, level?: ?string, remove?: mixed}>  $rows  keyed by draft index
     * @param  array{name?: ?string, level?: ?string}  $added
     */
    public function revise(CvExtractionResult $draft, array $rows, array $added, bool $confirming): CvExtractionResult
    {
        $skills = [];

        foreach ($draft->skills as $index => $skill) {
            $row = $rows[$index] ?? [];
            if (filter_var($row['remove'] ?? false, FILTER_VALIDATE_BOOL)) {
                continue;
            }

            [$skillId, $name] = $this->identify($skill->skillId, $skill->name);
            $evidence = $skill->evidence;
            $level = SkillLevel::tryFrom((string) ($row['level'] ?? ''));
            $typed = $row['name'] ?? null;

            if ($typed !== null) {
                [$typedId, $typedName] = $this->identify(null, $typed);
                if ($this->key($typedId, $typedName) !== $this->key($skillId, $name)) {
                    $evidence = null;
                    // The preselected level is the old match's suggestion, not a rating.
                    $level = $level === $skill->suggestedLevel ? SkillLevel::Unknown : $level ?? SkillLevel::Unknown;
                }
                [$skillId, $name] = [$typedId, $typedName];
            }

            $level ??= $confirming ? SkillLevel::Unknown : $skill->suggestedLevel;
            $this->keep($skills, new CvDraftSkill($skillId, $name, $level, $evidence, $skill->intent), false);
        }

        if (($added['name'] ?? null) !== null) {
            [$skillId, $name] = $this->identify(null, $added['name']);
            $level = SkillLevel::tryFrom((string) ($added['level'] ?? '')) ?? SkillLevel::Unknown;

            $this->keep($skills, new CvDraftSkill($skillId, $name, $level, null), true);
        }

        return new CvExtractionResult(array_values($skills), $draft->experienceNotes, $draft->usedFallback, $draft->fallbackReason);
    }

    private function key(?int $skillId, string $name): string
    {
        return $skillId === null ? 'custom:'.mb_strtolower($name) : (string) $skillId;
    }

    /**
     * Keeps one entry per skill and intent, because the profile does. An added
     * skill is an explicit choice; between two corrected rows the higher level wins.
     *
     * @param  array<string, CvDraftSkill>  $skills
     */
    private function keep(array &$skills, CvDraftSkill $skill, bool $explicit): void
    {
        $key = $this->key($skill->skillId, $skill->name).'|'.$skill->intent->value;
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
