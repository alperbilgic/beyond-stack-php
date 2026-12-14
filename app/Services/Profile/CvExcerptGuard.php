<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Data\CvDraftSkill;
use App\Data\CvExtractionResult;

/**
 * Keeps the imported text of a draft from adding up to a copy of the CV (D2).
 * Unlisted skill names, experience notes and evidence together may quote at
 * most half of its words. Text beyond that is dropped, never reworded, so the
 * draft states nothing the CV did not. Catalog names are not imported text.
 */
final class CvExcerptGuard
{
    /** Words that must match in a row to count as quoted. */
    private const RUN = 3;

    private const MAX_LABEL_LENGTH = 60;

    private const MAX_LABEL_WORDS = 5;

    public function apply(CvExtractionResult $result, string $source): CvExtractionResult
    {
        $words = $this->words($source);
        /** @var array<int, true> $quoted positions of $words kept in some field */
        $quoted = [];

        // Names come first: a skill without an acceptable name cannot be kept.
        $named = array_values(array_filter($result->skills, function (CvDraftSkill $skill) use ($words, &$quoted): bool {
            return $skill->skillId !== null || ($this->isLabel($skill->name) && $this->fits($skill->name, $words, $quoted));
        }));

        $notes = [];
        foreach ($result->experienceNotes as $note) {
            if ($this->fits($note, $words, $quoted)) {
                $notes[] = $note;
            }
        }

        $skills = [];
        foreach ($named as $skill) {
            $evidence = $skill->evidence !== null && $this->fits($skill->evidence, $words, $quoted) ? $skill->evidence : null;
            $skills[] = new CvDraftSkill($skill->skillId, $skill->name, $skill->suggestedLevel, $evidence, $skill->intent);
        }

        return new CvExtractionResult($skills, $notes, $result->usedFallback, $result->fallbackReason);
    }

    private function isLabel(string $name): bool
    {
        return mb_strlen($name) <= self::MAX_LABEL_LENGTH && count($this->words($name)) <= self::MAX_LABEL_WORDS;
    }

    /**
     * Records the words a text quotes, unless that would pass half of them.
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

    /** @return list<string> */
    private function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(mb_scrub($text, 'UTF-8')), flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
