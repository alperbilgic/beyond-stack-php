<?php

declare(strict_types=1);

namespace App\Services\Review;

use App\Enums\GapStatus;
use App\Enums\ProposalStatus;
use App\Enums\RequirementSource;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Enums\StepStatus;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\LearningStep;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Services\Capabilities\CapabilityLibrary;
use App\Services\Catalog\SkillMatcher;
use App\Services\Gap\GapService;
use App\Services\Gap\LearnerEvidence;
use DomainException;
use InvalidArgumentException;

/**
 * Manages unlisted skill proposals and review queue transitions (decision D3):
 * propose, approve, match, decline, rename and remove. Relinking keeps
 * capability and step outcome keys intact so completed work retains credit.
 */
final class ProposalService
{
    private const CHANGED = 'This proposal changed since you opened the queue. The queue is reloaded: check it and decide again.';

    private const REQUEST_BASICS = 'http:request-basics';

    public function __construct(
        private readonly SkillMatcher $matcher,
        private readonly CapabilityLibrary $library,
        private readonly GapService $gap,
    ) {}

    public function propose(Learner $l, string $name, SkillIntent $i, ?Goal $g = null): SkillProposal|Skill
    {
        $cleanName = trim($name);
        if ($cleanName === '') {
            throw new InvalidArgumentException('Skill name cannot be empty.');
        }

        if ($g !== null && $g->learner_id !== $l->id) {
            throw new InvalidArgumentException('The goal does not belong to this learner.');
        }

        $catalogSkill = $this->matcher->findByName($cleanName);
        if ($catalogSkill !== null) {
            return $catalogSkill;
        }

        /** @var SkillProposal $proposal */
        $proposal = $l->getConnection()->transaction(function () use ($l, $cleanName, $i, $g): SkillProposal {
            $proposal = $this->findOpenProposal($l->id, $i, $cleanName);

            if ($proposal === null) {
                $proposal = $l->proposals()->create([
                    'proposed_name' => $cleanName,
                    'intent' => $i,
                    'status' => ProposalStatus::Pending,
                    'resolved_skill_id' => null,
                    'reviewer_reason' => null,
                ]);
            } elseif (self::proposalStatus($proposal->status) === ProposalStatus::Declined) {
                $proposal->fill([
                    'status' => ProposalStatus::Pending,
                    'resolved_skill_id' => null,
                    'reviewer_reason' => null,
                    'review_version' => $proposal->review_version + 1,
                ]);
                $proposal->save();
            }

            if ($this->findCustomLearnerSkills($l->id, $i, $proposal->proposed_name) === []) {
                $l->skills()->create([
                    'skill_id' => null,
                    'custom_name' => $proposal->proposed_name,
                    'level' => SkillLevel::Unknown,
                    'intent' => $i,
                    'evidence_note' => null,
                ]);
            }

            if ($i === SkillIntent::Target && $g !== null) {
                $this->ensureProposalRequirement($g, $proposal);
            }

            return $proposal;
        });

        return $proposal->refresh();
    }

    /**
     * $seenVersion and $seenName are the review version and name the reviewer
     * was shown; a decision on a proposal that changed since then is refused.
     *
     * @throws DomainException
     */
    public function approve(SkillProposal $p, ?int $seenVersion = null, ?string $seenName = null): Skill
    {
        /** @var Skill $skill */
        $skill = $p->getConnection()->transaction(function () use ($p, $seenVersion, $seenName): Skill {
            $proposal = SkillProposal::query()->findOrFail($p->id);
            if (self::proposalStatus($proposal->status) !== ProposalStatus::Pending) {
                throw new DomainException('Only pending proposals can be approved.');
            }
            self::ensureUnchanged($proposal, $seenVersion, $seenName);

            $skill = $this->matcher->findByName($proposal->proposed_name);
            if ($skill === null) {
                $skill = Skill::query()->create([
                    'id' => max((int) Skill::query()->max('id'), 0) + 1,
                    'name' => trim($proposal->proposed_name),
                    'parent_id' => null,
                    'is_catalog' => true,
                ]);
            }

            $proposal->fill([
                'status' => ProposalStatus::Approved,
                'resolved_skill_id' => $skill->id,
                'reviewer_reason' => null,
            ]);
            $proposal->save();

            $this->relink($proposal, $skill);

            return $skill;
        });

        $p->refresh();

        return $skill;
    }

    public function match(SkillProposal $p, Skill $s, ?int $seenVersion = null, ?string $seenName = null): void
    {
        if (! $s->is_catalog) {
            throw new InvalidArgumentException('A proposal can only be matched to a catalog skill.');
        }

        $p->getConnection()->transaction(function () use ($p, $s, $seenVersion, $seenName): void {
            $proposal = SkillProposal::query()->findOrFail($p->id);
            if (self::proposalStatus($proposal->status) !== ProposalStatus::Pending) {
                throw new DomainException('Only pending proposals can be matched.');
            }
            self::ensureUnchanged($proposal, $seenVersion, $seenName);

            $proposal->fill([
                'status' => ProposalStatus::Matched,
                'resolved_skill_id' => $s->id,
                'reviewer_reason' => null,
            ]);
            $proposal->save();

            $this->relink($proposal, $s);
        });

        $p->refresh();
    }

    public function decline(SkillProposal $p, string $reason, ?int $seenVersion = null, ?string $seenName = null): void
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException('A decline reason is required.');
        }

        $p->getConnection()->transaction(function () use ($p, $cleanReason, $seenVersion, $seenName): void {
            $proposal = SkillProposal::query()->findOrFail($p->id);
            if (self::proposalStatus($proposal->status) !== ProposalStatus::Pending) {
                throw new DomainException('Only pending proposals can be declined.');
            }
            self::ensureUnchanged($proposal, $seenVersion, $seenName);

            $proposal->fill([
                'status' => ProposalStatus::Declined,
                'resolved_skill_id' => null,
                'reviewer_reason' => $cleanReason,
            ]);
            $proposal->save();
        });

        $p->refresh();
    }

    public function rename(SkillProposal $p, string $name): void
    {
        $cleanName = trim($name);
        if ($cleanName === '') {
            throw new InvalidArgumentException('Skill name cannot be empty.');
        }

        $catalogSkill = $this->matcher->findByName($cleanName);
        if ($catalogSkill !== null) {
            throw new DomainException("'{$catalogSkill->name}' is already in the catalog.");
        }

        $p->getConnection()->transaction(function () use ($p, $cleanName): void {
            $proposal = SkillProposal::query()->findOrFail($p->id);
            $status = self::proposalStatus($proposal->status);
            if (! in_array($status, [ProposalStatus::Pending, ProposalStatus::Declined], true)) {
                throw new DomainException('Approved or matched proposals cannot be renamed.');
            }

            if ($this->hasOtherOpenProposalWithName($proposal, $cleanName)) {
                throw new DomainException("An open proposal named '{$cleanName}' already exists.");
            }

            $oldName = $proposal->proposed_name;
            $proposal->proposed_name = $cleanName;
            $proposal->review_version++;
            $proposal->save();

            $intent = self::skillIntent($proposal->intent);
            if ($this->hasOtherOpenProposalWithName($proposal, $oldName)) {
                if ($this->findCustomLearnerSkills($proposal->learner_id, $intent, $cleanName) === []) {
                    LearnerSkill::query()->create([
                        'learner_id' => $proposal->learner_id,
                        'skill_id' => null,
                        'custom_name' => $cleanName,
                        'level' => SkillLevel::Unknown,
                        'intent' => $intent,
                        'evidence_note' => null,
                    ]);
                }
            } else {
                foreach ($this->findCustomLearnerSkills($proposal->learner_id, $intent, $oldName) as $learnerSkill) {
                    $learnerSkill->custom_name = $cleanName;
                    $learnerSkill->save();
                }
            }

            $requirements = GoalRequirement::query()
                ->where('skill_proposal_id', $proposal->id)
                ->orderBy('id')
                ->get();

            foreach ($requirements as $requirement) {
                $requirement->custom_skill_name = $cleanName;
                $requirement->save();

                LearningStep::query()
                    ->where('goal_requirement_id', $requirement->id)
                    ->update(['skill_label' => $cleanName]);
            }
        });

        $p->refresh();
    }

    public function remove(SkillProposal $p): void
    {
        $p->getConnection()->transaction(function () use ($p): void {
            $proposal = SkillProposal::query()->findOrFail($p->id);
            $status = self::proposalStatus($proposal->status);
            if (! in_array($status, [ProposalStatus::Pending, ProposalStatus::Declined], true)) {
                throw new DomainException('Approved or matched proposals cannot be removed.');
            }

            $intent = self::skillIntent($proposal->intent);
            if (! $this->hasOtherOpenProposalWithName($proposal, $proposal->proposed_name)) {
                foreach ($this->findCustomLearnerSkills($proposal->learner_id, $intent, $proposal->proposed_name) as $learnerSkill) {
                    $learnerSkill->delete();
                }
            }

            $requirementIds = GoalRequirement::query()
                ->where('skill_proposal_id', $proposal->id)
                ->pluck('id')
                ->all();

            if ($requirementIds !== []) {
                LearningStep::query()
                    ->whereIn('goal_requirement_id', $requirementIds)
                    ->update(['goal_requirement_id' => null]);

                GoalRequirement::query()
                    ->whereIn('id', $requirementIds)
                    ->delete();
            }

            $proposal->delete();
        });
    }

    /**
     * The learner's goals with a path whose skill gap an approved or matched
     * proposal affects, newest first. Each gap is read, without writing, as a
     * revision preview would derive it; for a learning target the stored
     * requirements count too.
     *
     * @return list<Goal>
     */
    public function affectedGoals(SkillProposal $p): array
    {
        if (! in_array(self::proposalStatus($p->status), [ProposalStatus::Approved, ProposalStatus::Matched], true)) {
            return [];
        }

        $skill = $p->resolvedSkill;
        if ($skill === null) {
            return [];
        }

        return array_values(Goal::query()
            ->where('learner_id', $p->learner_id)
            ->whereHas('paths')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (Goal $goal): bool => $this->gapUses($goal, $p, $skill))
            ->all());
    }

    /**
     * A requirement in scope is affected when it is on the resolved skill. A
     * known skill also counts where its name decides the classification: the
     * HTTP basics, and a custom requirement under the proposed name.
     */
    private function gapUses(Goal $goal, SkillProposal $proposal, Skill $skill): bool
    {
        $known = self::skillIntent($proposal->intent) === SkillIntent::Known;
        $showsApis = in_array($skill->name, [...LearnerEvidence::ENDPOINT_FRAMEWORKS, ...LearnerEvidence::API_SKILLS], true);
        $proposedName = mb_strtolower(trim($proposal->proposed_name));

        // A match can fold the proposal's requirement into a target the goal
        // already had. The derived gap hides that target while the outcome
        // covers it, yet the revision still changes the merged exercise.
        if (! $known && $goal->requirements()->where('skill_id', $skill->id)->exists()) {
            return true;
        }

        foreach ($this->gap->project($goal)->items as $item) {
            if ($item->status === GapStatus::Excluded) {
                continue;
            }

            if ($item->skillId === $skill->id) {
                return true;
            }

            if ($known && (
                ($showsApis && $item->capabilityKey === self::REQUEST_BASICS)
                || ($item->skillId === null && mb_strtolower(trim((string) $item->customSkillName)) === $proposedName)
            )) {
                return true;
            }
        }

        return false;
    }

    /**
     * Called inside a decision's transaction, on the freshly read proposal.
     */
    private static function ensureUnchanged(SkillProposal $proposal, ?int $seenVersion, ?string $seenName): void
    {
        if (($seenVersion !== null && $proposal->review_version !== $seenVersion)
            || ($seenName !== null && $proposal->proposed_name !== $seenName)) {
            throw new DomainException(self::CHANGED);
        }
    }

    private function ensureProposalRequirement(Goal $goal, SkillProposal $proposal): void
    {
        if ($goal->requirements()->where('skill_proposal_id', $proposal->id)->exists()) {
            return;
        }

        $capability = $this->library->customFor($proposal->proposed_name, $goal->agreed_outcome ?? '');

        $existingByKey = $goal->requirements()
            ->with('proposal')
            ->where('capability_key', $capability->key)
            ->orderBy('id')
            ->first();

        if (
            $existingByKey !== null
            && $existingByKey->skill_id === null
            && ($existingByKey->skill_proposal_id === null || $existingByKey->proposal === null)
        ) {
            $existingByKey->skill_proposal_id = $proposal->id;
            $existingByKey->custom_skill_name = $proposal->proposed_name;
            $existingByKey->save();

            return;
        }

        $capabilityKey = $existingByKey === null
            ? $capability->key
            : $this->uniqueCapabilityKey($goal, $capability->key);

        $goal->requirements()->create([
            'skill_id' => null,
            'skill_proposal_id' => $proposal->id,
            'custom_skill_name' => $proposal->proposed_name,
            'capability_key' => $capabilityKey,
            'source' => RequirementSource::Target,
            'required_level' => $capability->requiredLevel,
            'reason' => $capability->reason,
            'gap_status' => GapStatus::NeedsPractice,
            'skip_reason' => null,
            'clarification_question' => null,
            'clarification_answer' => null,
            'is_essential' => $capability->essential,
        ]);
    }

    private function uniqueCapabilityKey(Goal $goal, string $baseKey): string
    {
        /** @var array<string, true> $taken */
        $taken = [];
        foreach ($goal->requirements()->pluck('capability_key') as $key) {
            $taken[(string) $key] = true;
        }

        if (! isset($taken[$baseKey])) {
            return $baseKey;
        }

        $suffix = 2;
        while (isset($taken[$baseKey.'-'.$suffix])) {
            $suffix++;
        }

        return $baseKey.'-'.$suffix;
    }

    private function relink(SkillProposal $proposal, Skill $skill): void
    {
        $this->relinkLearnerSkill($proposal, $skill);
        $this->relinkRequirements($proposal, $skill);
    }

    private function relinkLearnerSkill(SkillProposal $proposal, Skill $skill): void
    {
        $intent = self::skillIntent($proposal->intent);
        $existingCatalog = LearnerSkill::query()
            ->where('learner_id', $proposal->learner_id)
            ->where('skill_id', $skill->id)
            ->where('intent', $intent->value)
            ->orderBy('id')
            ->first();

        $customRows = $this->findCustomLearnerSkills($proposal->learner_id, $intent, $proposal->proposed_name);
        $keepCustomRows = $this->hasOtherOpenProposalWithName($proposal, $proposal->proposed_name);

        if ($existingCatalog !== null) {
            if ($intent === SkillIntent::Known && $customRows !== []) {
                $merged = $this->mergeKnownMetadata([$existingCatalog, ...$customRows]);
                $existingCatalog->fill($merged);
                $existingCatalog->save();
            }

            if (! $keepCustomRows) {
                foreach ($customRows as $customRow) {
                    $customRow->delete();
                }
            }

            return;
        }

        if (! $keepCustomRows && $customRows !== []) {
            $primary = array_shift($customRows);
            $attributes = [
                'skill_id' => $skill->id,
                'custom_name' => null,
            ];
            if ($intent === SkillIntent::Known) {
                $attributes = [...$attributes, ...$this->mergeKnownMetadata([$primary, ...$customRows])];
            } else {
                $attributes['level'] = SkillLevel::Unknown;
            }
            $primary->fill($attributes);
            $primary->save();

            foreach ($customRows as $duplicate) {
                $duplicate->delete();
            }

            return;
        }

        $metadata = $intent === SkillIntent::Known && $customRows !== []
            ? $this->mergeKnownMetadata($customRows)
            : ['level' => SkillLevel::Unknown, 'evidence_note' => null];

        LearnerSkill::query()->create([
            'learner_id' => $proposal->learner_id,
            'skill_id' => $skill->id,
            'custom_name' => null,
            'level' => $metadata['level'],
            'intent' => $intent,
            'evidence_note' => $metadata['evidence_note'],
        ]);
    }

    /**
     * @param  non-empty-list<LearnerSkill>  $rows
     * @return array{level: SkillLevel, evidence_note: ?string}
     */
    private function mergeKnownMetadata(array $rows): array
    {
        $bestLevel = SkillLevel::Unknown;
        $evidence = null;

        foreach ($rows as $row) {
            $candidateLevel = self::skillLevel($row->level);
            if ($candidateLevel->rank() > $bestLevel->rank()) {
                $bestLevel = $candidateLevel;
            }

            if (trim((string) $evidence) === '' && trim((string) $row->evidence_note) !== '') {
                $evidence = $row->evidence_note;
            }
        }

        return [
            'level' => $bestLevel,
            'evidence_note' => $evidence,
        ];
    }

    private function relinkRequirements(SkillProposal $proposal, Skill $skill): void
    {
        $requirements = GoalRequirement::query()
            ->where('skill_proposal_id', $proposal->id)
            ->orderBy('id')
            ->get();

        foreach ($requirements as $requirement) {
            $existing = GoalRequirement::query()
                ->where('goal_id', $requirement->goal_id)
                ->where('skill_id', $skill->id)
                ->whereKeyNot($requirement->id)
                ->whereIn('source', [RequirementSource::Target->value, RequirementSource::Added->value])
                ->orderBy('id')
                ->first();

            if ($existing !== null) {
                $proposalHasCompleted = $this->hasCompletedSteps($requirement);
                $existingHasCompleted = $this->hasCompletedSteps($existing);

                if ($proposalHasCompleted && ! $existingHasCompleted) {
                    $requirement->skill_id = $skill->id;
                    $requirement->custom_skill_name = null;
                    $requirement->save();

                    LearningStep::query()
                        ->where('goal_requirement_id', $existing->id)
                        ->update([
                            'goal_requirement_id' => $requirement->id,
                            'skill_label' => $skill->name,
                        ]);

                    LearningStep::query()
                        ->where('goal_requirement_id', $requirement->id)
                        ->update(['skill_label' => $skill->name]);

                    $existing->delete();
                } else {
                    if (
                        self::gapStatus($existing->gap_status) === GapStatus::Excluded
                        && self::gapStatus($requirement->gap_status) !== GapStatus::Excluded
                    ) {
                        $existing->fill([
                            'gap_status' => self::gapStatus($requirement->gap_status),
                            'skip_reason' => $requirement->skip_reason,
                        ]);
                        $existing->save();
                    }

                    LearningStep::query()
                        ->where('goal_requirement_id', $requirement->id)
                        ->update([
                            'goal_requirement_id' => $existing->id,
                            'skill_label' => $skill->name,
                        ]);

                    $requirement->delete();
                }

                continue;
            }

            $requirement->skill_id = $skill->id;
            $requirement->custom_skill_name = null;
            $requirement->save();

            LearningStep::query()
                ->where('goal_requirement_id', $requirement->id)
                ->update(['skill_label' => $skill->name]);
        }
    }

    private function findOpenProposal(int $learnerId, SkillIntent $intent, string $name): ?SkillProposal
    {
        $normalized = mb_strtolower(trim($name));

        $matches = SkillProposal::query()
            ->where('learner_id', $learnerId)
            ->where('intent', $intent->value)
            ->whereIn('status', [ProposalStatus::Pending->value, ProposalStatus::Declined->value])
            ->orderBy('id')
            ->get()
            ->filter(static fn (SkillProposal $proposal): bool => mb_strtolower(trim($proposal->proposed_name)) === $normalized);

        return $matches->first(static fn (SkillProposal $proposal): bool => self::proposalStatus($proposal->status) === ProposalStatus::Pending)
            ?? $matches->first();
    }

    /**
     * @return list<LearnerSkill>
     */
    private function findCustomLearnerSkills(int $learnerId, SkillIntent $intent, string $name): array
    {
        $normalized = mb_strtolower(trim($name));

        return LearnerSkill::query()
            ->where('learner_id', $learnerId)
            ->whereNull('skill_id')
            ->where('intent', $intent->value)
            ->orderBy('id')
            ->get()
            ->filter(static fn (LearnerSkill $skill): bool => mb_strtolower(trim((string) $skill->custom_name)) === $normalized)
            ->values()
            ->all();
    }

    private function hasCompletedSteps(GoalRequirement $requirement): bool
    {
        return LearningStep::query()
            ->where('goal_requirement_id', $requirement->id)
            ->where('status', StepStatus::Completed->value)
            ->exists();
    }

    private function hasOtherOpenProposalWithName(SkillProposal $proposal, string $name): bool
    {
        $normalized = mb_strtolower(trim($name));
        $intent = self::skillIntent($proposal->intent);

        return SkillProposal::query()
            ->where('learner_id', $proposal->learner_id)
            ->where('intent', $intent->value)
            ->whereKeyNot($proposal->id)
            ->whereIn('status', [ProposalStatus::Pending->value, ProposalStatus::Declined->value])
            ->get()
            ->contains(static fn (SkillProposal $other): bool => mb_strtolower(trim($other->proposed_name)) === $normalized);
    }

    private static function proposalStatus(mixed $value): ProposalStatus
    {
        return $value instanceof ProposalStatus ? $value : ProposalStatus::from((string) $value);
    }

    private static function skillIntent(mixed $value): SkillIntent
    {
        return $value instanceof SkillIntent ? $value : SkillIntent::from((string) $value);
    }

    private static function skillLevel(mixed $value): SkillLevel
    {
        return $value instanceof SkillLevel ? $value : SkillLevel::from((string) $value);
    }

    private static function gapStatus(mixed $value): GapStatus
    {
        return $value instanceof GapStatus ? $value : GapStatus::from((string) $value);
    }
}
