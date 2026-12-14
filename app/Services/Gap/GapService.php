<?php

declare(strict_types=1);

namespace App\Services\Gap;

use App\Data\GapItem;
use App\Data\GapReport;
use App\Enums\GapStatus;
use App\Enums\RequirementSource;
use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Goal;
use App\Models\GoalRequirement;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\Skill;
use App\Services\Capabilities\Capability;
use App\Services\Capabilities\CapabilityLibrary;
use App\Services\Catalog\SkillGraphService;
use App\Services\Catalog\SkillMatcher;
use Illuminate\Support\Facades\DB;

/**
 * Derives a goal's requirements from its agreed outcome and target skills,
 * classifies each against the learner's evidence (decision D4) and persists
 * them as goal_requirements, keeping the learner's edits. A report always
 * classifies against the current profile; only recalculate writes.
 *
 * @phpstan-type Profile array{bySkillId: array<int, LearnerSkill>, byLabel: array<string, LearnerSkill>, endpoint: ?LearnerSkill, api: ?LearnerSkill}
 * @phpstan-type Assessment array{status: GapStatus, evidence: ?string, skipReason: ?string, question: ?string, support: ?LearnerSkill}
 * @phpstan-type PlanEntry array{capability: Capability, row: ?GoalRequirement, source: RequirementSource, skillId: ?int, customName: ?string}
 */
final class GapService
{
    public const CLARIFICATION_QUESTION = 'Have you implemented an endpoint yourself?';

    public const ANSWER_YES = 'yes';

    public const ANSWER_NO = 'no';

    public const ANSWER_SKIPPED = 'skipped';

    private const REQUEST_BASICS = 'http:request-basics';

    private const IMPLEMENTED_CLAUSE = 'You have implemented an endpoint yourself';

    /** @var array<string, ?Skill> */
    private array $skillsByName = [];

    public function __construct(
        private readonly CapabilityLibrary $library,
        private readonly SkillMatcher $matcher,
        private readonly LearnerEvidence $learnerEvidence,
        private readonly SkillGraphService $graph,
    ) {}

    /**
     * Derives, classifies and persists the goal's requirements, then reports
     * them. Excluded requirements stay excluded, clarification answers and
     * learner-added requirements are kept.
     */
    public function recalculate(Goal $goal): GapReport
    {
        DB::transaction(function () use ($goal): void {
            $profile = $this->profile($this->learnerOf($goal));
            $existing = $goal->requirements()->with(['skill', 'proposal'])->orderBy('id')->get()->values()->all();

            $keptIds = [];
            foreach ($this->plan($existing, (string) $goal->agreed_outcome) as $entry) {
                $keptIds[] = $this->persist($goal, $entry, $profile)->id;
            }

            $goal->requirements()->whereNotIn('id', $keptIds)->delete();
        });

        return $this->report($goal);
    }

    /**
     * Reads the persisted requirements and classifies them against the
     * learner's current profile without writing anything. Stored learner
     * edits (exclusions and clarification answers) still apply. A target the
     * current outcome already covers is not listed on its own.
     */
    public function report(Goal $goal): GapReport
    {
        $profile = $this->profile($this->learnerOf($goal));
        $rows = $goal->requirements()->with(['skill', 'proposal'])->orderBy('id')->get()->values()->all();

        return $this->reportOf($goal, $rows, $profile);
    }

    /**
     * The report recalculate would return, without writing anything: the
     * requirements are derived and classified in memory, keeping the
     * learner's stored edits as recalculate does. A requirement recalculate
     * would add has no id yet (its requirementId is null); one it would
     * delete is left out.
     */
    public function project(Goal $goal): GapReport
    {
        $profile = $this->profile($this->learnerOf($goal));
        $existing = $goal->requirements()->with(['skill', 'proposal'])->orderBy('id')->get()->values()->all();

        $rows = [];
        foreach ($this->plan($existing, (string) $goal->agreed_outcome) as $entry) {
            $rows[] = $this->staged($goal, $entry, $profile);
        }

        return $this->reportOf($goal, $rows, $profile);
    }

    /**
     * Classifies the requirement rows against the learner's profile. A
     * target the goal's outcome already covers is not listed on its own.
     *
     * @param  list<GoalRequirement>  $rows
     * @param  Profile  $profile
     */
    private function reportOf(Goal $goal, array $rows, array $profile): GapReport
    {
        $covered = $this->coveredSkillIds((string) $goal->agreed_outcome);

        $items = [];
        $supports = [];
        foreach ($this->inLibraryOrder($rows) as $row) {
            if ($this->isCoveredTarget($row, $covered)) {
                continue;
            }

            $assessment = $this->assess($row->capability_key, $row->skill_id, $row->custom_skill_name, self::requiredLevel($row->required_level), $row->clarification_answer, $profile);
            $excluded = self::gapStatus($row->gap_status) === GapStatus::Excluded;
            $items[] = new GapItem(
                capabilityKey: $row->capability_key,
                skillId: $row->skill_id,
                customSkillName: $row->custom_skill_name,
                skillLabel: $this->labelOf($row),
                requiredLevel: self::requiredLevel($row->required_level),
                reason: $row->reason,
                status: $excluded ? GapStatus::Excluded : $assessment['status'],
                evidence: $assessment['evidence'],
                skipReason: $excluded ? $row->skip_reason : $assessment['skipReason'],
                clarificationQuestion: $excluded ? $row->clarification_question : $assessment['question'],
                clarificationAnswer: $row->clarification_answer,
                isEssential: $row->is_essential,
                requirementId: $row->id,
                hasCatalogRelationships: $row->skill !== null && $this->graph->hasRelationships($row->skill),
            );
            $supports[] = $assessment['support'];
        }

        $inScope = array_filter($items, fn (GapItem $item): bool => $item->status !== GapStatus::Excluded);
        $fullyCovered = $inScope !== []
            && array_filter($inScope, fn (GapItem $item): bool => $item->status !== GapStatus::CarriesOver) === [];

        return new GapReport(
            $goal->id,
            $items,
            $fullyCovered,
            $fullyCovered ? $this->coverageEvidence($items, $supports) : [],
        );
    }

    /**
     * The requirements the goal should have: the outcome's capabilities, then
     * the learner's target and added rows. When the outcome matches no curated
     * capability, catalog skills named or implied by the outcome are derived
     * next, and a non-empty outcome with no targets at all falls back to a
     * deterministic outcome capability. A target the outcome covers is kept
     * (the report hides it while the outcome covers it), so editing the outcome
     * later never loses it.
     *
     * @param  list<GoalRequirement>  $existing
     * @return list<PlanEntry>
     */
    private function plan(array $existing, string $outcome): array
    {
        $byKey = [];
        $nonOutcomeSkillIds = [];
        foreach ($existing as $row) {
            $byKey[$row->capability_key] ??= $row;
            if (self::source($row->source) !== RequirementSource::Outcome && $row->skill_id !== null) {
                $nonOutcomeSkillIds[(int) $row->skill_id] = true;
            }
        }

        $entries = [];
        $used = [];
        $curated = $this->library->matchOutcome($outcome);

        foreach ($curated as $capability) {
            $row = $byKey[$capability->key] ?? null;
            if ($row !== null) {
                $used[$row->id] = true;
            }
            $skill = $this->firstSkill($capability);
            $entries[$capability->key] = [
                'capability' => $capability,
                'row' => $row,
                'source' => $row !== null ? self::source($row->source) : RequirementSource::Outcome,
                'skillId' => $skill?->id,
                'customName' => $skill === null ? $capability->customSkillName : null,
            ];
        }

        if ($curated === [] && trim($outcome) !== '') {
            foreach ($this->outcomeCatalogSkills($outcome) as $skill) {
                $capability = $this->library->outcomeSkillFor($skill->name);
                $row = $byKey[$capability->key] ?? null;
                // A non-curated target or added row (such as a relinked custom proposal) keeps its own key.
                if ($row === null && isset($nonOutcomeSkillIds[(int) $skill->id])) {
                    continue;
                }
                if ($row !== null) {
                    $used[$row->id] = true;
                }
                $entries[$capability->key] = [
                    'capability' => $capability,
                    'row' => $row,
                    'source' => $row !== null ? self::source($row->source) : RequirementSource::Outcome,
                    'skillId' => $skill->id,
                    'customName' => null,
                ];
            }
        }

        foreach ($existing as $row) {
            if (isset($used[$row->id]) || self::source($row->source) === RequirementSource::Outcome) {
                continue;
            }

            $entry = $this->targetEntry($row, $outcome);
            if ($entry !== null && ! isset($entries[$entry['capability']->key])) {
                $entries[$entry['capability']->key] = $entry;
            }
        }

        if ($entries === [] && trim($outcome) !== '') {
            $fallback = $this->library->outcomeFallbackFor($outcome);
            $row = $byKey[$fallback->key] ?? null;
            $entries[$fallback->key] = [
                'capability' => $fallback,
                'row' => $row,
                'source' => $row !== null ? self::source($row->source) : RequirementSource::Outcome,
                'skillId' => null,
                'customName' => $fallback->customSkillName,
            ];
        }

        return array_values($entries);
    }

    /**
     * Catalog skills directly mentioned in the outcome followed by skills
     * implied by domain concepts, deduplicated in order.
     *
     * @return list<Skill>
     */
    private function outcomeCatalogSkills(string $outcome): array
    {
        $skills = [];
        $seen = [];

        foreach ($this->matcher->findInText($outcome) as $skill) {
            $id = (int) $skill->id;
            if (! isset($seen[$id])) {
                $seen[$id] = true;
                $skills[] = $skill;
            }
        }

        foreach ($this->library->outcomeConceptSkills($outcome) as $name) {
            $skill = $this->skillNamed($name);
            if ($skill !== null && ! isset($seen[(int) $skill->id])) {
                $seen[(int) $skill->id] = true;
                $skills[] = $skill;
            }
        }

        return $skills;
    }

    /**
     * A Target or Added row's capability: its curated capability when it
     * names one, else a generic capability for its catalog skill, else a
     * custom capability. A non-curated row keeps its stored key, so a custom
     * target relinked to an approved skill keeps its outcome key.
     *
     * @return PlanEntry|null
     */
    private function targetEntry(GoalRequirement $row, string $outcome): ?array
    {
        if ($this->library->has($row->capability_key)) {
            $capability = $this->library->get($row->capability_key);
            $skill = $row->skill ?? $this->firstSkill($capability);

            return [
                'capability' => $capability,
                'row' => $row,
                'source' => self::source($row->source),
                'skillId' => $skill?->id,
                'customName' => $skill === null ? ($row->custom_skill_name ?? $capability->customSkillName) : null,
            ];
        }

        if ($row->skill !== null) {
            return [
                'capability' => $this->keyed($this->library->genericFor($row->skill->name), $row->capability_key),
                'row' => $row,
                'source' => self::source($row->source),
                'skillId' => $row->skill->id,
                'customName' => null,
            ];
        }

        $name = trim((string) ($row->custom_skill_name ?? $row->proposal?->proposed_name));
        if ($name === '') {
            return null;
        }

        return [
            'capability' => $this->keyed($this->library->customFor($name, $outcome), $row->capability_key),
            'row' => $row,
            'source' => self::source($row->source),
            'skillId' => null,
            'customName' => $name,
        ];
    }

    /**
     * The capability under the requirement's stored key, when it has one.
     */
    private function keyed(Capability $capability, string $storedKey): Capability
    {
        if (trim($storedKey) === '' || $storedKey === $capability->key) {
            return $capability;
        }

        return new Capability(
            key: $storedKey,
            title: $capability->title,
            keywords: $capability->keywords,
            catalogSkillNames: $capability->catalogSkillNames,
            customSkillName: $capability->customSkillName,
            requiredLevel: $capability->requiredLevel,
            reason: $capability->reason,
            essential: $capability->essential,
            prerequisiteKeys: $capability->prerequisiteKeys,
            exercises: $capability->exercises,
        );
    }

    /**
     * Ids of the catalog skills the outcome's capabilities name.
     *
     * @return array<int, true>
     */
    private function coveredSkillIds(string $outcome): array
    {
        $covered = [];
        foreach ($this->library->matchOutcome($outcome) as $capability) {
            foreach ($capability->catalogSkillNames as $name) {
                $skill = $this->skillNamed($name);
                if ($skill !== null) {
                    $covered[$skill->id] = true;
                }
            }
        }

        return $covered;
    }

    /**
     * A selected catalog target whose generic item would repeat a skill the
     * outcome's capabilities already practise. Only the redundant generic
     * key is hidden: a proposal relinked to that skill keeps its own stable
     * outcome key and stays in the gap.
     *
     * @param  array<int, true>  $covered
     */
    private function isCoveredTarget(GoalRequirement $row, array $covered): bool
    {
        return self::source($row->source) === RequirementSource::Target
            && $row->skill !== null
            && isset($covered[$row->skill->id])
            && $row->capability_key === $this->library->genericFor($row->skill->name)->key;
    }

    /**
     * @param  PlanEntry  $entry
     * @param  Profile  $profile
     */
    private function persist(Goal $goal, array $entry, array $profile): GoalRequirement
    {
        $row = $this->staged($goal, $entry, $profile);
        $row->save();

        return $row;
    }

    /**
     * The requirement row as recalculate stores it, filled but not saved,
     * with its skill and proposal relations in step with the new values.
     *
     * @param  PlanEntry  $entry
     * @param  Profile  $profile
     */
    private function staged(Goal $goal, array $entry, array $profile): GoalRequirement
    {
        $capability = $entry['capability'];
        $row = $entry['row'] ?? new GoalRequirement(['goal_id' => $goal->id]);
        $excluded = $row->exists && self::gapStatus($row->gap_status) === GapStatus::Excluded;
        $assessment = $this->assess(
            $capability->key,
            $entry['skillId'],
            $entry['customName'],
            $capability->requiredLevel,
            $row->exists ? $row->clarification_answer : null,
            $profile,
        );

        $row->fill([
            'skill_id' => $entry['skillId'],
            'custom_skill_name' => $entry['customName'],
            'capability_key' => $capability->key,
            'source' => $entry['source'],
            'required_level' => $capability->requiredLevel,
            'reason' => $capability->reason,
            'is_essential' => $capability->essential,
        ]);

        if (! $excluded) {
            $row->fill([
                'gap_status' => $assessment['status'],
                'skip_reason' => $assessment['skipReason'],
                'clarification_question' => $assessment['question'],
            ]);
        }

        if (! $row->relationLoaded('skill') || $row->skill?->id !== $entry['skillId']) {
            $row->setRelation('skill', $entry['skillId'] !== null ? Skill::query()->find($entry['skillId']) : null);
        }
        if (! $row->relationLoaded('proposal')) {
            $row->setRelation('proposal', null);
        }

        return $row;
    }

    /**
     * Classifies one requirement against the learner's profile.
     *
     * @param  Profile  $profile
     * @return Assessment
     */
    private function assess(string $key, ?int $skillId, ?string $customName, SkillLevel $required, ?string $answer, array $profile): array
    {
        if ($key === self::REQUEST_BASICS) {
            return $this->assessRequestBasics($answer, $profile);
        }

        $known = $skillId !== null
            ? ($profile['bySkillId'][$skillId] ?? null)
            : ($customName !== null ? ($profile['byLabel'][mb_strtolower(trim($customName))] ?? null) : null);

        if ($known !== null && LearnerEvidence::levelOf($known->level)->meets($required)) {
            return $this->carried($known);
        }

        return $this->assessment(GapStatus::NeedsPractice, $this->noteClause($known));
    }

    /**
     * HTTP basics carry over for a learner who has built endpoints, are
     * uncertain (with the clarifying question) for an unrated API skill
     * without evidence, and need practice otherwise. A stored answer wins.
     *
     * @param  Profile  $profile
     * @return Assessment
     */
    private function assessRequestBasics(?string $answer, array $profile): array
    {
        $endpoint = $profile['endpoint'];
        $api = $profile['api'];

        if ($answer === self::ANSWER_YES) {
            if ($endpoint !== null) {
                return [...$this->carried($endpoint), 'question' => self::CLARIFICATION_QUESTION];
            }

            return [
                'status' => GapStatus::CarriesOver,
                'evidence' => self::IMPLEMENTED_CLAUSE,
                'skipReason' => 'You said you have implemented an endpoint yourself, so HTTP requests and responses carry over.',
                'question' => self::CLARIFICATION_QUESTION,
                'support' => null,
            ];
        }

        if ($answer === self::ANSWER_NO) {
            return $this->assessment(GapStatus::NeedsPractice, $this->noteClause($api), self::CLARIFICATION_QUESTION);
        }

        if ($answer === self::ANSWER_SKIPPED) {
            return $this->assessment(GapStatus::Uncertain, $this->noteClause($api), self::CLARIFICATION_QUESTION);
        }

        if ($endpoint !== null) {
            return $this->carried($endpoint);
        }

        if ($api !== null && LearnerEvidence::levelOf($api->level) === SkillLevel::Unknown && trim((string) $api->evidence_note) === '') {
            return $this->assessment(GapStatus::Uncertain, null, self::CLARIFICATION_QUESTION);
        }

        return $this->assessment(GapStatus::NeedsPractice, $this->noteClause($api));
    }

    /**
     * @return Assessment
     */
    private function carried(LearnerSkill $support): array
    {
        $clause = $this->evidenceClause($support);

        return [
            'status' => GapStatus::CarriesOver,
            'evidence' => $clause,
            'skipReason' => "{$clause}, so this carries over.",
            'question' => null,
            'support' => $support,
        ];
    }

    /**
     * @return Assessment
     */
    private function assessment(GapStatus $status, ?string $evidence, ?string $question = null): array
    {
        return [
            'status' => $status,
            'evidence' => $evidence,
            'skipReason' => null,
            'question' => $question,
            'support' => null,
        ];
    }

    /**
     * A complete clause for the learner's evidence: their note, quoted and
     * attributed, else the level they stated.
     */
    private function evidenceClause(LearnerSkill $skill): string
    {
        return $this->noteClause($skill)
            ?? "You listed {$skill->label()} as \"".LearnerEvidence::levelOf($skill->level)->label().'"';
    }

    /**
     * The learner's note quoted verbatim in a clause, or null without a note.
     */
    private function noteClause(?LearnerSkill $skill): ?string
    {
        $note = trim((string) $skill?->evidence_note);

        return $skill !== null && $note !== '' ? "Your {$skill->label()} note says \"{$note}\"" : null;
    }

    /**
     * One line per supporting skill (or stated experience) of the carried items.
     *
     * @param  list<GapItem>  $items
     * @param  list<?LearnerSkill>  $supports
     * @return list<string>
     */
    private function coverageEvidence(array $items, array $supports): array
    {
        $lines = [];
        foreach ($items as $index => $item) {
            if ($item->status !== GapStatus::CarriesOver) {
                continue;
            }

            $support = $supports[$index];
            $note = $support !== null ? trim((string) $support->evidence_note) : '';
            $line = match (true) {
                $support !== null && $note !== '' => $support->label().' ('.LearnerEvidence::levelOf($support->level)->label().'): '.$note,
                $support !== null => $support->label().' ('.LearnerEvidence::levelOf($support->level)->label().')',
                default => $item->evidence ?? $item->skipReason,
            };

            if ($line !== null && ! in_array($line, $lines, true)) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * @return Profile
     */
    private function profile(Learner $learner): array
    {
        $known = $learner->skills()
            ->with('skill')
            ->where('intent', SkillIntent::Known->value)
            ->orderBy('id')
            ->get();

        $bySkillId = [];
        $byLabel = [];
        foreach ($known as $skill) {
            if ($skill->skill_id !== null) {
                $current = $bySkillId[$skill->skill_id] ?? null;
                if ($current === null || LearnerEvidence::levelOf($skill->level)->rank() > LearnerEvidence::levelOf($current->level)->rank()) {
                    $bySkillId[$skill->skill_id] = $skill;
                }
            }

            $label = mb_strtolower(trim($skill->label()));
            $current = $byLabel[$label] ?? null;
            if ($current === null || LearnerEvidence::levelOf($skill->level)->rank() > LearnerEvidence::levelOf($current->level)->rank()) {
                $byLabel[$label] = $skill;
            }
        }

        return [
            'bySkillId' => $bySkillId,
            'byLabel' => $byLabel,
            'endpoint' => $this->learnerEvidence->endpointSkill($learner),
            'api' => $this->learnerEvidence->apiSkill($learner),
        ];
    }

    /**
     * Curated capabilities in library order, then the rest by id.
     *
     * @param  list<GoalRequirement>  $rows
     * @return list<GoalRequirement>
     */
    private function inLibraryOrder(array $rows): array
    {
        $rank = [];
        foreach ($this->library->all() as $index => $capability) {
            $rank[$capability->key] = $index;
        }

        usort(
            $rows,
            fn (GoalRequirement $a, GoalRequirement $b): int => [$rank[$a->capability_key] ?? PHP_INT_MAX, $a->id]
                <=> [$rank[$b->capability_key] ?? PHP_INT_MAX, $b->id],
        );

        return $rows;
    }

    private function labelOf(GoalRequirement $row): string
    {
        return $row->skill->name
            ?? $row->custom_skill_name
            ?? $row->proposal->proposed_name
            ?? $row->capability_key;
    }

    /**
     * The first of the capability's catalog skill names that resolves.
     */
    private function firstSkill(Capability $capability): ?Skill
    {
        foreach ($capability->catalogSkillNames as $name) {
            $skill = $this->skillNamed($name);
            if ($skill !== null) {
                return $skill;
            }
        }

        return null;
    }

    private function skillNamed(string $name): ?Skill
    {
        if (! array_key_exists($name, $this->skillsByName)) {
            $this->skillsByName[$name] = $this->matcher->findByName($name);
        }

        return $this->skillsByName[$name];
    }

    private function learnerOf(Goal $goal): Learner
    {
        return $goal->learner()->firstOrFail();
    }

    private static function source(mixed $value): RequirementSource
    {
        return $value instanceof RequirementSource ? $value : RequirementSource::from((string) $value);
    }

    private static function gapStatus(mixed $value): GapStatus
    {
        return $value instanceof GapStatus ? $value : GapStatus::from((string) $value);
    }

    private static function requiredLevel(mixed $value): SkillLevel
    {
        return $value instanceof SkillLevel ? $value : SkillLevel::from((string) $value);
    }
}
