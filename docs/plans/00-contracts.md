# Shared contracts and global constraints

Every Fleet worker reads this file before its task. It fixes every name that crosses plans (decision D18). A task may consume only what this file or an earlier task's Produces line names. A task that creates something listed here uses the exact name, namespace and signature given below.

**Spec:** `docs/product-spec.md`, `docs/engineering-spec.md`. **Decisions:** `docs/decisions.md`.

## Global Constraints

- `declare(strict_types=1);` in every PHP file under `app/`, `database/`, `routes/` and `tests/`.
- PHP `^8.3` (composer.json). Laravel 13. SQLite. Blade only: no Vite, no Node build, no JS framework. Small inline vanilla JS is allowed only where a form cannot do the job.
- No new composer dependency (standing rule: ask the owner).
- `composer check` (Pint `--test`, PHPStan level 6 on `app/`, `php artisan test`) is green before every commit.
- Every commit message ends with `Decision: D<n>`, one line per decision, using only D1–D7 (D18). Never squash, rebase, amend or force-push.
- Never commit `.env`, keys, real names, real emails or absolute local paths. Fictional learners and CVs only.
- Tests never touch the network: bind `Tests\Support\FakeLlmClient` or use `Http::fake()`. `phpunit.xml` already sets `LLM_ENABLED=false`.
- Feature tests use `RefreshDatabase` and seed the catalog with `$this->seed(\Database\Seeders\SkillCatalogSeeder::class)`.
- Controllers stay thin: a Form Request validates, a service in `app/Services/<Area>` acts, then the controller redirects (PRG). Every route that takes a model id resolves it **inside the current learner's scope**, and another learner's id gives 404.
- UI copy is English. Exact strings this file pins are used verbatim.
- `.worklog/README.md` is written only by the task whose Files block lists it (D9).

## Review Focus

These are the inputs the spec implies but its walkthroughs never exercise. Each one has a test in the task named.

1. **Cross-learner ids.** Learner A requests learner B's goal, step, requirement or proposal by id and gets 404, never a 500 or B's data. Tests are in GOAL Task 2, GAP Task 3, PATH Task 2 and REVIEW Task 2.
2. **Bad CV input.** A non-PDF upload, an empty file, a PDF over 5 MB, an image-only PDF with no text, or pasted text with no catalog match each show the recovery prompt ("retry or enter skills manually"). Nothing is written to disk or the database. Tests are in PROFILE Task 1 and PROFILE Task 2.
3. **Plausible but wrong LLM output.** Unknown catalog ids, outcome keys not in the gap, minutes ≤ 0 or > 240, empty fields or extra prose around the JSON each fall back exactly like a network error. Nothing from such a response is persisted. Tests are in AGENT Task 1 and PATH Task 1.
4. **Repeated submits.** Pressing **Build my path** twice creates one active path. Completing an already completed step changes nothing. Applying the same revision twice changes nothing the second time. Tests are in GAP Task 3, PATH Task 2 and PATH Task 3.
5. **Proposal duplicates.** Proposing a name that already exists in the catalog (case-insensitive) offers the catalog skill instead of creating a proposal. Approving or matching twice never creates a second learning target. Tests are in REVIEW Task 1.

## Enums — `app/Enums/*.php`, string-backed (BASE Task 2)

| Enum | Cases (case = value) | Extra methods |
|---|---|---|
| `SkillLevel` | `Unknown='unknown'`, `FollowExample='follow_example'`, `WorkIndependently='work_independently'`, `GuideOthers='guide_others'` | `label(): string` ("Unknown", "Can follow an example", "Can work independently", "Can guide someone else"); `rank(): int` (0..3); `meets(SkillLevel $required): bool` (Unknown never meets anything above Unknown) |
| `SkillIntent` | `Known='known'`, `Target='target'` | `label(): string` ("I know this", "I want to learn this") |
| `ProposalStatus` | `Pending`, `Approved`, `Matched`, `Declined` (lower-case values) | |
| `GoalType` | `Role`, `Project`, `Stack` | |
| `GoalStatus` | `Draft`, `Active`, `Completed` | |
| `GapStatus` | `CarriesOver='carries_over'`, `NeedsPractice='needs_practice'`, `Uncertain='uncertain'`, `Excluded='excluded'` | `label(): string` ("Carries over", "Needs practice", "Uncertain", "Out of scope") |
| `RequirementSource` | `Outcome='outcome'`, `Target='target'`, `Added='added'` | |
| `PathGenerationMode` | `Personalized='personalized'`, `BasicFallback='basic_fallback'` | `label(): string`. BasicFallback is exactly `Basic path (LLM unavailable)` |
| `PathStatus` | `Active`, `Completed` | |
| `StepStatus` | `Pending`, `Completed`, `Skipped` | |
| `ExerciseVariant` | `Intro='intro'`, `Port='port'`, `Practice='practice'` | |
| `LlmFailureReason` | `Disabled='disabled'`, `ForcedOutage='forced_outage'`, `Transport='transport'`, `InvalidResponse='invalid_response'` | |
| `InterpretationMode` | `Llm='llm'`, `Basic='basic'`, `Manual='manual'` | |

## DTOs — `app/Data/*.php`, `final readonly class`, constructor promotion (BASE Task 2)

Lists are `list<...>` in PHPDoc. Each DTO has `toArray(): array` and `static fromArray(array $data): self` (round-trip), used for the session and for LLM validation.

- `CvDraftSkill(?int $skillId, string $name, SkillLevel $suggestedLevel, ?string $evidence, SkillIntent $intent = SkillIntent::Known)`
- `CvExtractionResult(list<CvDraftSkill> $skills, list<string> $experienceNotes, bool $usedFallback, ?LlmFailureReason $fallbackReason)`
- `GoalInterpretationResult(string $rawGoal, ?string $suggestedOutcome, GoalType $goalType, list<int> $targetSkillIds, bool $isConcrete, ?string $scopeNotes, InterpretationMode $mode, ?LlmFailureReason $fallbackReason)`
- `LearnerSkillSnapshot(?int $skillId, string $skillLabel, SkillLevel $level, SkillIntent $intent, ?string $evidence)`
- `LearnerContext(int $learnerId, string $displayName, ?string $experienceSummary, list<LearnerSkillSnapshot> $skills)`
- `GoalContext(int $goalId, string $rawInput, string $agreedOutcome, GoalType $goalType, ?string $scopeNotes)`
- `GapItem(string $capabilityKey, ?int $skillId, ?string $customSkillName, string $skillLabel, SkillLevel $requiredLevel, string $reason, GapStatus $status, ?string $evidence, ?string $skipReason, ?string $clarificationQuestion, ?string $clarificationAnswer, bool $isEssential, ?int $requirementId, bool $hasCatalogRelationships = true)`
- `GapReport(int $goalId, list<GapItem> $items, bool $fullyCovered, list<string> $coverageEvidence)` with `actionable(): list<GapItem>` (status NeedsPractice or Uncertain), `carried(): list<GapItem>`, `byKey(string $capabilityKey): ?GapItem`, `keys(): list<string>` (all non-excluded keys)
- `PlannedStep(string $outcomeKey, string $skillLabel, string $title, string $exercise, string $rationale, int $estimatedMinutes, string $completionCriterion, ?int $goalRequirementId, bool $isOptional = false)`
- `PersonalizedPathResult(list<PlannedStep> $steps, PathGenerationMode $mode, ?LlmFailureReason $fallbackReason)`
- `RevisedStep(int $stepId, PlannedStep $replacement)`
- `PathRevisionPreview(int $learningPathId, PersonalizedPathResult $candidate, list<PlannedStep> $added, list<int> $removedStepIds, list<RevisedStep> $revised, list<int> $retainedCompletedStepIds)` with `isEmpty(): bool` (no added, removed or revised)
- `ProgressSummary(list<int> $completedStepIds, ?int $nextStepId, int $remainingMinutes, int $totalMinutes, bool $isComplete)`

## LLM layer — `app/Services/Llm/` (BASE Task 2 interface, AGENT Task 1 client)

- `interface LlmClientInterface`
  - `extractProfileFromCv(string $cvText, array $catalogSkills): CvExtractionResult`
  - `interpretGoal(string $rawGoal, array $selectedSkills, array $catalogSkills): GoalInterpretationResult`
  - `personalizePath(LearnerContext $context, GoalContext $goal, GapReport $gap): PersonalizedPathResult`
  - `$catalogSkills` and `$selectedSkills` are `list<array{id:int,name:string,parent_id:?int}>`. Every method throws `LlmUnavailableException` on any failure. It never returns partial data.
- `final class LlmUnavailableException extends \RuntimeException` with `public readonly LlmFailureReason $reason` and `__construct(LlmFailureReason $reason, string $message = '', ?\Throwable $previous = null)`
- `final class DisabledLlmClient implements LlmClientInterface`: always throws the `Disabled` reason
- `final class LlmOutageSwitch`: `isForced(): bool` (true when `config('llm.force_failure')` or the session key `llm_outage` is true), `setForced(bool $forced): void` (session). The client checks it before every call and throws `ForcedOutage`.
- `App\Providers\LlmServiceProvider` binds `LlmClientInterface`: to `DisabledLlmClient` in BASE Task 2, then to `OpenAiCompatibleLlmClient` in AGENT Task 1.
- `Tests\Support\FakeLlmClient implements LlmClientInterface` (`tests/Support/FakeLlmClient.php`): `static bind(): self` (registers the instance in the container), `willExtract(CvExtractionResult)`, `willInterpret(GoalInterpretationResult)`, `willPersonalize(PersonalizedPathResult)`, `failWith(LlmFailureReason $reason, ?string $method = null)` (null = every method), `calls(string $method): int`. An unconfigured method throws `Disabled`.

## Models — `app/Models/*.php` (BASE Task 3)

Tables follow engineering spec §4, with these additions:

- `goal_requirements.capability_key` (string), `goal_requirements.source` (`RequirementSource`)
- `goals.interpretation_mode` (`InterpretationMode`, nullable), `goals.fallback_reason` (nullable string)
- `learning_steps.is_optional` (bool, default false)
- `skills.id` keeps the ids from `skills.json`. Approved additions take ids above the current maximum.

Models with enum casts and relations:

- `Skill` (`parent()`, `children()`, `learnerSkills()`)
- `Learner` (`skills()` → LearnerSkill, `proposals()`, `goals()`, `currentGoal(): ?Goal` = latest non-completed goal, else latest)
- `LearnerSkill` (`learner()`, `skill()`, `label(): string` = skill name or custom_name)
- `SkillProposal` (`learner()`, `resolvedSkill()`)
- `Goal` (`learner()`, `requirements()`, `paths()`, `activePath(): ?LearningPath`)
- `GoalRequirement` (`goal()`, `skill()`, `proposal()`)
- `LearningPath` (`goal()`, `steps()` ordered by `sort_order`)
- `LearningStep` (`path()`, `requirement()`)

Each model has a factory.

## Catalog — `app/Services/Catalog/` (BASE Task 4)

- `SkillCatalogImporter::import(?string $path = null): int`: default `base_path('skills.json')`. Upserts by id and returns the count. Running it twice changes nothing.
- `SkillGraphService`: `parent(Skill $s): ?Skill`, `children(Skill $s): Collection<int, Skill>`, `ancestors(Skill $s): list<Skill>` (nearest first), `related(Skill $s): Collection<int, Skill>` (siblings), `hasRelationships(Skill $s): bool`
- `SkillMatcher`: `findInText(string $text): list<Skill>`. Case-insensitive, whole-word, catalog names plus the aliases in `SkillMatcher::ALIASES` (at least `'REST APIs'=>'REST API'`, `'RESTful'=>'REST API'`, `'Postgres'=>'PostgreSQL'`, `'JS'=>'JavaScript'`, `'TS'=>'TypeScript'`, `'React'=>'React.js'`, `'Node'=>'Node.js'`, `'Vue'=>'Vue.js'`, `'Golang'=>'Golang'`). `findByName(string $name): ?Skill` matches a name case-insensitively.
- `Database\Seeders\SkillCatalogSeeder` (import), `Database\Seeders\LearnerSeeder` (the two fictional learners below), and `DatabaseSeeder` calls both.
- Seeded learners (slug, display name, summary, skills as name/level/intent/evidence):
  - `django-api-builder`, "Django API Builder", summary "Built and maintained REST APIs with Django and SQL for four years.", skills: Python/work_independently, Django/work_independently/"Built REST endpoints with Django REST framework", REST API/work_independently/"Implemented REST endpoints for a task tracker", SQL/work_independently/"Wrote SQL queries and migrations"
  - `api-consumer`, "API Consumer", summary "Frontend developer who consumed REST APIs from React; has not implemented server routes.", skills: JavaScript/work_independently, React.js/work_independently, REST API/follow_example/"Consumed REST APIs from the frontend", JSON/follow_example

## Capability library — `app/Services/Capabilities/` (CAP Task 1)

- `ExerciseTemplate(ExerciseVariant $variant, string $title, string $exercise, string $completionCriterion, int $minutes, string $rationale)` (readonly). `$rationale` may contain `{evidence}` and `{skill}` placeholders.
- `Capability(string $key, string $title, list<string> $keywords, list<string> $catalogSkillNames, ?string $customSkillName, SkillLevel $requiredLevel, string $reason, bool $essential, list<string> $prerequisiteKeys, array<string, ExerciseTemplate> $exercises)` (readonly), keyed by `ExerciseVariant->value`. Plus `exercise(ExerciseVariant $v): ?ExerciseTemplate`.
- `CapabilityLibrary`: `all(): list<Capability>`, `get(string $key): Capability` (throws `\OutOfBoundsException`), `has(string $key): bool`, `matchOutcome(string $outcome): list<Capability>` (keyword match plus transitive prerequisites, prerequisites first, stable order), `suggestOutcomeForSkills(list<string> $skillNames): ?string`, `genericFor(string $skillLabel): Capability` (key `skill:<slug>`), `customFor(string $name, string $outcome): Capability` (key `custom:<slug>`, essential, no catalog skills), `isConcreteOutcome(string $text): bool` (a build verb such as build, create, implement, write, ship or make, plus at least one matched capability)
- Fixed capability keys (outcome keys) and the facts they pin:
  - `http:request-basics`: skills REST API, API. Required follow_example. Not essential. Intro exercise "15 minutes · Call a sample endpoint and identify the request method, status and JSON body." No port variant.
  - `laravel:list-endpoint`: skills Laravel, PHP, REST API. Required work_independently. Essential. Keywords include "list", "lists", "api", "endpoint", "get /tasks". Prerequisite `http:request-basics`. Port exercise text verbatim: title "Port a list endpoint you have written before", exercise "Create GET /tasks in Laravel.", criterion "A request returns two example tasks as JSON.", 20 minutes. Practice variant for learners without endpoint experience.
  - `laravel:create-endpoint`: keywords "accepts a new task", "create", "post", "add a task". POST /tasks validates and returns 201. Prerequisite `laravel:list-endpoint`.
  - `sql:task-storage`: skills SQL. Keywords "database", "store", "stores", "persist", "sql", "relational", "sqlite", "mysql", "postgres". Reason "The outcome stores tasks in a relational database and queries them with SQL."
  - `auth:restrict-access`: skills JWT, custom name "Authentication". Keywords "authentication", "auth", "login", "restrict", "token", "jwt". Prerequisite `laravel:list-endpoint`. The exercise restricts the task endpoints to authenticated requests.
  - `testing:feature-tests`: skills Automation Testing. Keywords "test", "tests", "testing", "automated testing".
  - `suggestOutcomeForSkills(['Laravel'])` returns exactly "Build a Laravel API that lists tasks and accepts a new task."

## Services shared across plans

| Name | Producer | Signature |
|---|---|---|
| `CurrentLearner` (`app/Support/CurrentLearner.php`) | BASE Task 5 | `get(): ?Learner`, `require(): Learner` (throws `NoLearnerSelectedException`, which renders as a redirect to `learners.index`), `set(Learner $l): void` |
| `CvTextExtractor` | PROFILE Task 1 | `fromUpload(UploadedFile $file): string` (throws `UnreadableCvException`) |
| `CvDraftService` | PROFILE Task 1 | `extract(string $text): CvExtractionResult`, `store(CvExtractionResult $r): void` / `current(): ?CvExtractionResult` / `discard(): void` (session key `cv_draft`) |
| `ProfileService` | PROFILE Task 1 | `confirmDraft(Learner $l, CvExtractionResult $draft, ?string $experienceSummary): void` (persists skills, calls `CvDraftService::discard`), `setSkill(Learner $l, Skill $s, SkillIntent $i, SkillLevel $lvl, ?string $evidence): LearnerSkill`, `removeSkill(LearnerSkill $ls): void`, `context(Learner $l): LearnerContext` |
| `GoalInterpreter` | GOAL Task 1 | `interpret(string $rawGoal, list<Skill> $selectedSkills): GoalInterpretationResult` |
| `GoalService` | GOAL Task 1 | `createFromSkills(Learner $l, list<int> $targetSkillIds, list<int> $knownSkillIds): Goal`, `createFromDescription(Learner $l, string $raw): Goal`, `updateOutcome(Goal $g, string $outcome, ?string $scopeNotes): Goal`, `context(Goal $g): GoalContext` |
| `GapService` | GAP Task 1 | `recalculate(Goal $g): GapReport` (persists goal_requirements, keeping learner edits), `report(Goal $g): GapReport` (reads, never writes) |
| `GapEditService` | GAP Task 2 | `markKnown(Goal $g, Skill $s, SkillLevel $lvl): GapReport`, `exclude(GoalRequirement $r): ExclusionResult`, `restore(GoalRequirement $r): GapReport`, `addTarget(Goal $g, Skill $s): GapReport`, `answerClarification(GoalRequirement $r, bool $implemented): GapReport`, `skipClarification(GoalRequirement $r): GapReport`, `narrowOutcome(Goal $g, string $outcome): GapReport` |
| `PathGenerationService` | PATH Task 1 | `candidate(Goal $g, GapReport $gap): PersonalizedPathResult` (LLM, then validation, then basic fallback; never persists), `generate(Goal $g, GapReport $gap): LearningPath` (one active path per goal: returns the existing active path unchanged) |
| `BasicPathGenerator` | PATH Task 1 | `generate(GapReport $gap, GoalContext $goal, LearnerContext $learner, ?LlmFailureReason $reason): PersonalizedPathResult` |
| `ProgressService` | PATH Task 2 | `complete(LearningStep $s): void` (idempotent; the last step completes path and goal), `summary(LearningPath $p): ProgressSummary` |
| `PathRevisionService` | PATH Task 3 | `preview(LearningPath $p, PersonalizedPathResult $candidate): PathRevisionPreview`, `apply(LearningPath $p, PathRevisionPreview $preview): LearningPath` (idempotent) |
| `ProposalService` | REVIEW Task 1 | `propose(Learner $l, string $name, SkillIntent $i, ?Goal $g = null): SkillProposal\|Skill` (returns the catalog Skill when the name exists), `approve(SkillProposal $p): Skill`, `match(SkillProposal $p, Skill $s): void`, `decline(SkillProposal $p, string $reason): void`, `rename(SkillProposal $p, string $name): void`, `remove(SkillProposal $p): void` |

## Routes — each feature owns `routes/web/<feature>.php` (D17)

All routes except `learners.*` and `review.*` use the `learner` middleware alias (redirects to `learners.index` when no learner is selected).

| Name | Method and URI | Owner |
|---|---|---|
| `home` | GET `/` (dashboard: profile, goal, next exercise) | BASE Task 5 |
| `learners.index`, `learners.store`, `learners.switch` | GET `/learners`, POST `/learners`, POST `/learners/{learner}/switch` | BASE Task 5 |
| `llm.outage` | POST `/llm/outage` (toggle) | BASE Task 5 |
| `profile.import`, `profile.import.store` | GET/POST `/profile/import` | PROFILE Task 2 |
| `profile.draft`, `profile.draft.update`, `profile.draft.confirm` | GET `/profile/draft`, PUT `/profile/draft`, POST `/profile/draft/confirm` | PROFILE Task 2 |
| `profile.show`, `profile.skills.store`, `profile.skills.update`, `profile.skills.destroy` | GET `/profile`, POST `/profile/skills`, PUT/DELETE `/profile/skills/{learnerSkill}` | PROFILE Task 2 |
| `goals.create`, `goals.store-skills`, `goals.store-description` | GET `/goals/new`, POST `/goals/skills`, POST `/goals/describe` | GOAL Task 2 |
| `goals.outcome`, `goals.outcome.update` | GET/PUT `/goals/{goal}/outcome` | GOAL Task 2 |
| `gap.show` | GET `/goals/{goal}/gap` (outcome above the editable gap) | GAP Task 3 |
| `gap.known`, `gap.targets.store`, `gap.narrow` | POST `/goals/{goal}/gap/known`, `/gap/targets`, `/gap/narrow` | GAP Task 3 |
| `gap.exclude`, `gap.restore`, `gap.clarify` | POST `/goals/{goal}/gap/requirements/{requirement}/exclude`, `/restore`, `/clarify` | GAP Task 3 |
| `path.build` | POST `/goals/{goal}/path` (**Build my path**) | GAP Task 3 |
| `path.show`, `steps.complete` | GET `/goals/{goal}/path`, POST `/steps/{step}/complete` | PATH Task 2 |
| `path.retry`, `revision.preview`, `revision.apply`, `goals.edit`, `goals.update` | POST `/goals/{goal}/path/retry`, GET/POST `/goals/{goal}/revision`, GET `/goals/{goal}/edit`, PUT `/goals/{goal}` | PATH Task 4 |
| `proposals.store`, `proposals.update`, `proposals.destroy` | POST `/proposals`, PATCH/DELETE `/proposals/{proposal}` | REVIEW Task 2 |
| `review.index`, `review.approve`, `review.match`, `review.decline` | GET `/review`, POST `/review/{proposal}/approve`, `/match`, `/decline` | REVIEW Task 2 |
| `budget.update` | PUT `/settings/budget` | BUDGET Task 1 |

## UI kit — BASE Task 5

The layout is `resources/views/layouts/app.blade.php`: `@yield('title')`, `@yield('content')` and `@stack('styles')`. Its header holds the navigation (Profile, Goal, Path, Review), the current learner and the switcher, and the LLM status badge ("LLM: on", "LLM: off" or "LLM: simulated outage") with the outage toggle form. It also renders the flash `status` message and validation errors.

Anonymous components: `<x-alert type="info|warning|error">`, `<x-badge tone="success|warning|muted|info">`, `<x-card title="">`.

CSS classes in `public/css/app.css`: `.container .stack .grid .card .btn .btn-primary .btn-secondary .btn-link .badge .alert .table .form-field .form-inline .muted .diff-added .diff-removed .diff-revised .diff-retained .progress .progress-bar .step .step-completed .step-next`.

## V2 contracts — `docs/v2-ux-spec.md` (D22, D23)

Plans: SHELL (V2-1), GUIDE (V2-2), PICK (V2-3), PAGES Tasks 1–4 (V2-4a–d), V2ACC (V2-5). Every V1 name above stays valid.

- `learning_steps.instructions`: nullable JSON, migration `2026_12_20_000300_add_instructions_to_learning_steps_table.php` (GUIDE).
- `LearningStep::instructionList(): list<string>` (trimmed nonblank strings, `[]` for null) and `LearningStep::instructionsDigest(): string` (first 12 hex chars of sha256 of the JSON list) (GUIDE).
- `PlannedStep(string $outcomeKey, string $skillLabel, string $title, string $exercise, string $rationale, int $estimatedMinutes, string $completionCriterion, ?int $goalRequirementId, bool $isOptional = false, array $instructions = [])`; `toArray()` key `instructions`, `fromArray()` defaults to `[]` (GUIDE).
- `ExerciseTemplate(ExerciseVariant $variant, string $title, string $exercise, string $completionCriterion, int $minutes, string $rationale, array $instructions = [])` (GUIDE).
- New step instructions: 3–5 trimmed, nonblank, unnumbered strings. LLM wire key `instructions`; anything else is `InvalidResponse` (GUIDE).
- `RevisionController::describe()` rows gain `instructionsChanged: bool` (GUIDE).
- `Tests\Support\FakeLlmClient::steps(PlannedStep ...$steps): PersonalizedPathResult` (GUIDE).
- `<x-progress-bar :completed :total :remaining-minutes label>` and `<x-journey-bar>` (`App\View\Components\JourneyBar`); journey labels exactly `1. Profile`, `2. Goal`, `3. Skill Gap`, `4. Learning Path`, current stage `aria-current="step"` (SHELL).
- CSS tokens `--bg-canvas --bg-surface --bg-subtle --border --border-strong --ink-primary --ink-secondary --ink-muted --shadow-sm --shadow-md --radius-sm --radius-md --radius-lg --radius-pill`, V1 `--color-*`, `--radius`, `--space` aliases kept; added classes `.page-header .hero .pill .callout .callout-success .stepper .stepper-item .is-done .is-active .journey-bar .num .sr-only` and badge tones `primary`, `danger`, alert type `success` (SHELL).
- `/goals/new` catalog form marker `<input type="hidden" name="goal_form" value="catalog">`; view data `profileKnownSkillIds`, `profileTargetSkillIds`, `profileSkillIds`; badge text `From profile`; search placeholder `Filter skills by name...`; filters `All`, `From profile`, `To learn` (PICK).
- Path page hooks inside `#next-exercise`: `data-step-mission`, `data-step-instructions` (on the `<ol>`), `data-step-criterion`, `data-step-rationale`, `data-step-complete-form`; checklist key `data-checklist-key="{learnerId}:{pathId}:{stepId}:{digest}"`, storage key prefix `bs-checklist:` (PAGES Task 1).
- Home view data `progressSummary`, `targetSkillLabels`, `topKnownSkillLabels` (PAGES Task 2). Gap page section ids `#learning-target-summary`, `#gap-to-practice`, `#gap-needs-clarification`, `#gap-covered`, `#gap-out-of-scope` (PAGES Task 3).
