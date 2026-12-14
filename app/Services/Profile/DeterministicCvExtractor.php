<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Data\CvDraftSkill;
use App\Data\CvExtractionResult;
use App\Enums\LlmFailureReason;
use App\Enums\SkillLevel;
use App\Services\Catalog\SkillMatcher;

final class DeterministicCvExtractor
{
    private const MAX_NOTES = 5;

    private const MAX_EXCERPT_LENGTH = 200;

    public function __construct(private readonly SkillMatcher $matcher) {}

    public function extract(string $text, LlmFailureReason $reason): CvExtractionResult
    {
        // Drop malformed tokens whole so their remaining letters cannot become aliases.
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = preg_replace_callback('/\S+/', static fn (array $token): string => mb_check_encoding($token[0], 'UTF-8') ? $token[0] : '', $text) ?? '';
        }

        // Treat line breaks as boundaries as well, including CV lists without punctuation.
        $sentences = preg_split('/\R+|(?<=[.!?])\h+/u', $text, flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $skills = [];
        $notes = [];

        foreach ($sentences as $sentence) {
            $sentence = trim($sentence);
            $level = match (true) {
                preg_match('/\b(built|implemented|developed|designed|maintained|led)\b/iu', $sentence) === 1 => SkillLevel::WorkIndependently,
                preg_match('/\b(consumed|used|followed)\b/iu', $sentence) === 1 => SkillLevel::FollowExample,
                default => SkillLevel::Unknown,
            };
            $excerpt = mb_substr($sentence, 0, self::MAX_EXCERPT_LENGTH, 'UTF-8');

            if ($level === SkillLevel::WorkIndependently && count($notes) < self::MAX_NOTES) {
                $notes[] = $excerpt;
            }

            foreach ($this->matcher->findInText($sentence) as $skill) {
                if (isset($skills[$skill->id]) && $skills[$skill->id]->suggestedLevel->meets($level)) {
                    continue;
                }

                $skills[$skill->id] = new CvDraftSkill(
                    $skill->id,
                    $skill->name,
                    $level,
                    $level === SkillLevel::Unknown ? null : $excerpt,
                );
            }
        }

        return new CvExtractionResult(array_values($skills), $notes, true, $reason);
    }
}
