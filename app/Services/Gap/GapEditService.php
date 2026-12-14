<?php

declare(strict_types=1);

namespace App\Services\Gap;

use App\Data\GapReport;
use App\Enums\GapStatus;
use App\Enums\RequirementSource;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Skill;
use App\Services\Capabilities\Capability;
use App\Services\Capabilities\CapabilityLibrary;
use App\Services\Profile\ProfileService;

final class GapEditService
{
    public function __construct(
        private readonly GapService $gap,
        private readonly ProfileService $profile,
        private readonly CapabilityLibrary $library,
    ) {}

    public function markKnown(Goal $g, Skill $s, SkillLevel $lvl): GapReport
    {
        return $g->getConnection()->transaction(function () use ($g, $s, $lvl): GapReport {
            $learner = $g->learner()->firstOrFail();
            $known = $learner->skills()
                ->where('skill_id', $s->id)
                ->where('intent', SkillIntent::Known->value)
                ->orderBy('id')
                ->first();

            $this->profile->setSkill($learner, $s, SkillIntent::Known, $lvl, $known?->evidence_note);

            return $this->gap->recalculate($g->refresh());
        });
    }

    public function exclude(GoalRequirement $r): ExclusionResult
    {
        return $r->getConnection()->transaction(function () use ($r): ExclusionResult {
            $r->newQuery()->whereKey($r->id)->update(['gap_status' => GapStatus::Excluded->value]);
            $r->refresh();
            $goal = $r->goal()->firstOrFail();

            return new ExclusionResult(
                $this->gap->recalculate($goal),
                $r->is_essential,
                $this->affectedOutcomePart($r->capability_key, $goal->agreed_outcome),
            );
        });
    }

    public function restore(GoalRequirement $r): GapReport
    {
        return $this->updateRequirement($r, ['gap_status' => GapStatus::NeedsPractice->value]);
    }

    public function addTarget(Goal $g, Skill $s): GapReport
    {
        return $g->getConnection()->transaction(function () use ($g, $s): GapReport {
            $requirement = $g->requirements()->where('skill_id', $s->id)->orderBy('id')->first();
            if ($requirement === null) {
                $capability = $this->capabilityForSkill($s);
                $requirement = $g->requirements()->orderBy('id')->firstOrCreate(
                    ['capability_key' => $capability->key],
                    [
                        'skill_id' => $s->id,
                        'source' => RequirementSource::Added,
                        'required_level' => $capability->requiredLevel,
                        'reason' => $capability->reason,
                        'gap_status' => GapStatus::NeedsPractice,
                        'is_essential' => $capability->essential,
                    ],
                );
            }
            if ($requirement->getRawOriginal('source') === RequirementSource::Outcome->value) {
                $requirement->update(['source' => RequirementSource::Added]);
            }

            return $this->gap->recalculate($g->refresh());
        });
    }

    public function answerClarification(GoalRequirement $r, bool $implemented): GapReport
    {
        return $this->updateRequirement($r, [
            'clarification_answer' => $implemented ? GapService::ANSWER_YES : GapService::ANSWER_NO,
        ]);
    }

    public function skipClarification(GoalRequirement $r): GapReport
    {
        return $this->updateRequirement($r, ['clarification_answer' => GapService::ANSWER_SKIPPED]);
    }

    public function narrowOutcome(Goal $g, string $outcome): GapReport
    {
        return $g->getConnection()->transaction(function () use ($g, $outcome): GapReport {
            $g->newQuery()->whereKey($g->id)->update(['agreed_outcome' => $outcome]);

            return $this->gap->recalculate($g->refresh());
        });
    }

    /** @param array{gap_status: string}|array{clarification_answer: string} $attributes */
    private function updateRequirement(GoalRequirement $requirement, array $attributes): GapReport
    {
        return $requirement->getConnection()->transaction(function () use ($requirement, $attributes): GapReport {
            $requirement->newQuery()->whereKey($requirement->id)->update($attributes);

            return $this->gap->recalculate($requirement->goal()->firstOrFail());
        });
    }

    private function capabilityForSkill(Skill $skill): Capability
    {
        foreach ($this->library->all() as $capability) {
            if (in_array($skill->name, $capability->catalogSkillNames, true)) {
                return $capability;
            }
        }

        return $this->library->genericFor($skill->name);
    }

    private function affectedOutcomePart(string $key, ?string $outcome): ?string
    {
        if ($outcome === null || ! $this->library->has($key)) {
            return null;
        }

        foreach ($this->library->get($key)->keywords as $keyword) {
            $pattern = '/(?<![\p{L}\p{N}_])'.preg_quote($keyword, '/').'(?![\p{L}\p{N}_])/iu';
            if (preg_match($pattern, $outcome, $match, PREG_OFFSET_CAPTURE) === 1) {
                $phrase = substr($outcome, $match[0][1]);
                $parts = preg_split('/ and |[,;.]/', $phrase, 2);

                return trim($parts[0] ?? $phrase);
            }
        }

        return null;
    }
}
