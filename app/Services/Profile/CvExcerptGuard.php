<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Data\CvDraftSkill;
use App\Data\CvExtractionResult;
use App\Enums\SkillLevel;

/**
 * Keeps the experience notes and evidence from adding up to a copy of the CV
 * (D2). Together, the excerpts may quote at most half of its words. An excerpt
 * beyond that is replaced by a statement about the CV.
 */
final class CvExcerptGuard
{
    /** Words that must match in a row to count as quoted. */
    private const RUN = 3;

    public function apply(CvExtractionResult $result, string $source): CvExtractionResult
    {
        $words = $this->words($source);
        /** @var array<int, true> $quoted positions of $words kept in some excerpt */
        $quoted = [];
        $notes = [];

        foreach ($result->experienceNotes as $note) {
            if ($this->fits($note, $words, $quoted)) {
                $notes[] = $note;
            }
        }

        $skills = [];
        $built = [];
        foreach ($result->skills as $skill) {
            if ($skill->suggestedLevel->meets(SkillLevel::WorkIndependently)) {
                $built[] = $skill->name;
            }

            $evidence = $skill->evidence;
            if ($evidence !== null && ! $this->fits($evidence, $words, $quoted)) {
                $evidence = $this->statement($skill);
            }

            $skills[] = new CvDraftSkill($skill->skillId, $skill->name, $skill->suggestedLevel, $evidence, $skill->intent);
        }

        if (count($notes) < count($result->experienceNotes) && $built !== []) {
            $notes[] = 'Building experience with '.implode(', ', $built).', according to the CV.';
        }

        return new CvExtractionResult($skills, $notes, $result->usedFallback, $result->fallbackReason);
    }

    /**
     * Records the words an excerpt quotes, unless that would pass half of them.
     *
     * @param  list<string>  $words
     * @param  array<int, true>  $quoted
     */
    private function fits(string $excerpt, array $words, array &$quoted): bool
    {
        $excerptWords = $this->words($excerpt);
        $run = min(self::RUN, count($words), count($excerptWords));
        if ($run === 0) {
            return true;
        }

        $runs = [];
        for ($i = 0; $i <= count($excerptWords) - $run; $i++) {
            $runs[implode(' ', array_slice($excerptWords, $i, $run))] = true;
        }

        $total = $quoted;
        for ($i = 0; $i <= count($words) - $run; $i++) {
            if (isset($runs[implode(' ', array_slice($words, $i, $run))])) {
                $total += array_fill($i, $run, true);
            }
        }

        if (count($total) * 2 > count($words)) {
            return false;
        }

        $quoted = $total;

        return true;
    }

    /** The wording keeps "built" and "used", which later steps read as evidence. */
    private function statement(CvDraftSkill $skill): ?string
    {
        return match ($skill->suggestedLevel) {
            SkillLevel::Unknown => null,
            SkillLevel::FollowExample => "{$skill->name}: used it, according to the CV",
            default => "{$skill->name}: built with it, according to the CV",
        };
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(mb_scrub($text, 'UTF-8')), flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
