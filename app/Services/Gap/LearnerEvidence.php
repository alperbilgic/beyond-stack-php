<?php

declare(strict_types=1);

namespace App\Services\Gap;

use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Learner;
use App\Models\LearnerSkill;

/**
 * Reads what a learner's confirmed skills and notes say about building
 * server endpoints, the experience that decides the HTTP basics requirement.
 */
final class LearnerEvidence
{
    /**
     * Server frameworks, preferred as evidence because their experience ports
     * to another framework.
     */
    public const ENDPOINT_FRAMEWORKS = ['Django', 'Flask', 'FastAPI', 'Express.js', 'Nest.js', 'Spring Boot', 'Laravel'];

    /** Skills that name HTTP APIs themselves. */
    public const API_SKILLS = ['REST API', 'API'];

    public const BUILD_PATTERN = '/\b(built|implemented|developed|designed|maintained)\b/i';

    public function hasBuiltEndpoints(Learner $learner): bool
    {
        return $this->endpointSkill($learner) !== null;
    }

    /**
     * The known skill that best shows the learner has built endpoints: a skill
     * whose note says so before one that only has the level, a framework
     * before REST API or API. Null when there is none.
     */
    public function endpointSkill(Learner $learner): ?LearnerSkill
    {
        $names = array_map('mb_strtolower', [...self::ENDPOINT_FRAMEWORKS, ...self::API_SKILLS]);

        $best = null;
        $bestRank = null;
        foreach ($this->knownSkills($learner) as $skill) {
            $position = array_search(mb_strtolower($skill->label()), $names, true);
            if ($position === false) {
                continue;
            }

            $builtNote = self::noteShowsBuilding($skill->evidence_note);
            if (! $builtNote && ! self::levelOf($skill->level)->meets(SkillLevel::WorkIndependently)) {
                continue;
            }

            $rank = [$builtNote ? 0 : 1, $position];
            if ($bestRank === null || $rank < $bestRank) {
                $best = $skill;
                $bestRank = $rank;
            }
        }

        return $best;
    }

    /**
     * The known REST API or API skill, if the learner listed one.
     */
    public function apiSkill(Learner $learner): ?LearnerSkill
    {
        $names = array_map('mb_strtolower', self::API_SKILLS);

        foreach ($this->knownSkills($learner) as $skill) {
            if (in_array(mb_strtolower($skill->label()), $names, true)) {
                return $skill;
            }
        }

        return null;
    }

    /**
     * A learner skill's level as the enum, whether or not the cast applied.
     */
    public static function levelOf(mixed $value): SkillLevel
    {
        return $value instanceof SkillLevel ? $value : SkillLevel::from((string) $value);
    }

    public static function noteShowsBuilding(?string $note): bool
    {
        return $note !== null && preg_match(self::BUILD_PATTERN, $note) === 1;
    }

    /**
     * @return list<LearnerSkill>
     */
    private function knownSkills(Learner $learner): array
    {
        return $learner->skills()
            ->with('skill')
            ->where('intent', SkillIntent::Known->value)
            ->orderBy('id')
            ->get()
            ->values()
            ->all();
    }
}
