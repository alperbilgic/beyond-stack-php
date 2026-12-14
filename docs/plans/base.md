# BASE: Foundation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Steps use checkbox (`- [ ]`) syntax. Read `docs/plans/00-contracts.md` and `docs/decisions.md` first: every shared name below is fixed there.

**Goal:** The project rules, the domain contracts (enums, DTOs, LLM interface), the schema and models, the imported catalog with seeded learners, and the app shell. Every feature plan builds on these.

**Architecture:** Laravel conventions: `app/Enums`, `app/Data` (readonly DTOs), `app/Models`, `app/Services/<Area>`, `app/Support`, thin controllers, per-feature route files loaded by `routes/web.php`.

**Tech Stack:** PHP 8.3+, Laravel 13, SQLite, Blade, PHPUnit, Larastan 6, Pint.

**Spec:** `docs/product-spec.md`, `docs/engineering-spec.md`

## Global Constraints

See `docs/plans/00-contracts.md` § Global Constraints.

## Review Focus

See `docs/plans/00-contracts.md` § Review Focus. This plan has none of its tests. BASE Task 5 provides the scoping helper that items 1 and 4 rely on.

---

### Task 1: Project rules, spec alignment and the first worklog entries

**Files:**
- Modify: `AGENTS.md`
- Modify: `docs/engineering-spec.md`
- Modify: `.worklog/README.md`

**Interfaces:**
- Consumes: nothing
- Produces: the project rules in `AGENTS.md`, worklog entries `D4` and `D5`

- [ ] **Step 1: Replace the Laravel Boost block in `AGENTS.md`** (decision D8). Delete everything between `<laravel-boost-guidelines>` and `</laravel-boost-guidelines>` and the tags too. Write a short "Project rules" document of at most 45 lines. It covers: the stack (D1); `declare(strict_types=1)`; where code goes (Enums, Data, Models, Services/<Area>, Support, Http/Requests, thin controllers, `routes/web/<feature>.php`); `composer check` before every commit; `Decision: D<n>` trailers with D1–D7 only; no squash, rebase, amend or force-push; no `.env`, keys, real names, emails or absolute local paths; no new composer dependency without the owner; Laravel Boost is not used. Point to `docs/plans/00-contracts.md` and `docs/decisions.md`.
- [ ] **Step 2: Update `docs/engineering-spec.md` §5** (D10). Replace the single file `tests/Feature/AcceptanceWalkthroughTest.php` with `tests/Feature/Acceptance/Walkthrough1Test.php` … `Walkthrough7Test.php`, one per walkthrough. Change nothing else in the spec.
- [ ] **Step 3: Update `.worklog/README.md`** (D9). In "About your build", set the stack row to "PHP (PHP 8.3+, developed on PHP 8.5, Laravel 13, SQLite, Blade)" and the agent row to "Fleet orchestrator with Claude Code (Opus, Sonnet), Codex (GPT) and Antigravity (Gemini 4)". Add entries `### D4. ...` (gap analysis, levels, carryover, clarifying questions, scope edits, the curated capability library of D12) and `### D5. ...` (LLM interface, OpenAI-compatible client, retry, validation, deterministic fallback, D16 behavior). Use the existing D1 entry's fields (When: day 1, Area, Context, Options considered, Choice, Why, Agent's role, Commits, Looking back: "to fill at the end"), 12–16 lines each. Remove no existing line. Keep the file under 200 lines: check with `wc -l .worklog/README.md`.
- [ ] **Step 4: Verify**: run `composer check` and expect it green. Run `grep -n "laravel-boost" AGENTS.md` and expect no output.
- [ ] **Step 5: Commit**: `git commit -m "docs: project rules, per-walkthrough tests, worklog D4 and D5" -m "Decision: D1"`

### Task 2: Domain contracts: enums, DTOs, LLM interface and test fake

**Files:**
- Create: `app/Enums/SkillLevel.php`, `app/Enums/SkillIntent.php`, `app/Enums/ProposalStatus.php`, `app/Enums/GoalType.php`, `app/Enums/GoalStatus.php`, `app/Enums/GapStatus.php`, `app/Enums/RequirementSource.php`, `app/Enums/PathGenerationMode.php`, `app/Enums/PathStatus.php`, `app/Enums/StepStatus.php`, `app/Enums/ExerciseVariant.php`, `app/Enums/LlmFailureReason.php`, `app/Enums/InterpretationMode.php`
- Create: `app/Data/CvDraftSkill.php`, `app/Data/CvExtractionResult.php`, `app/Data/GoalInterpretationResult.php`, `app/Data/LearnerSkillSnapshot.php`, `app/Data/LearnerContext.php`, `app/Data/GoalContext.php`, `app/Data/GapItem.php`, `app/Data/GapReport.php`, `app/Data/PlannedStep.php`, `app/Data/PersonalizedPathResult.php`, `app/Data/RevisedStep.php`, `app/Data/PathRevisionPreview.php`, `app/Data/ProgressSummary.php`
- Create: `app/Services/Llm/LlmClientInterface.php`, `app/Services/Llm/LlmUnavailableException.php`, `app/Services/Llm/DisabledLlmClient.php`, `app/Services/Llm/LlmOutageSwitch.php`, `app/Providers/LlmServiceProvider.php`
- Modify: `bootstrap/providers.php`
- Create: `tests/Support/FakeLlmClient.php`
- Test: `tests/Unit/Enums/SkillLevelTest.php`, `tests/Unit/Data/DtoRoundTripTest.php`, `tests/Unit/Data/GapReportTest.php`, `tests/Feature/Llm/LlmBindingTest.php`

**Interfaces:**
- Consumes: nothing
- Produces: `SkillLevel`, `SkillIntent`, `ProposalStatus`, `GoalType`, `GoalStatus`, `GapStatus`, `RequirementSource`, `PathGenerationMode`, `PathStatus`, `StepStatus`, `ExerciseVariant`, `LlmFailureReason`, `InterpretationMode`, `CvDraftSkill`, `CvExtractionResult`, `GoalInterpretationResult`, `LearnerSkillSnapshot`, `LearnerContext`, `GoalContext`, `GapItem`, `GapReport`, `PlannedStep`, `PersonalizedPathResult`, `RevisedStep`, `PathRevisionPreview`, `ProgressSummary`, `LlmClientInterface`, `LlmUnavailableException`, `DisabledLlmClient`, `LlmOutageSwitch`, `LlmServiceProvider`, `FakeLlmClient` (every shape exactly as in `00-contracts.md`)

- [ ] **Step 1: Write the failing tests**

```php
// tests/Unit/Enums/SkillLevelTest.php
public function test_levels_rank_and_meet(): void
{
    $this->assertTrue(SkillLevel::WorkIndependently->meets(SkillLevel::FollowExample));
    $this->assertFalse(SkillLevel::Unknown->meets(SkillLevel::FollowExample));
    $this->assertTrue(SkillLevel::Unknown->meets(SkillLevel::Unknown));
    $this->assertSame('Can guide someone else', SkillLevel::GuideOthers->label());
}
// tests/Unit/Data/DtoRoundTripTest.php: one test per DTO: X::fromArray($x->toArray()) == $x,
//   including nested lists (GapReport with two GapItems, PathRevisionPreview with a RevisedStep).
// tests/Unit/Data/GapReportTest.php
public function test_actionable_and_keys_skip_carried_and_excluded(): void
{   // items: a carries_over, b needs_practice, c uncertain, d excluded
    $this->assertSame(['b', 'c'], array_map(fn ($i) => $i->capabilityKey, $report->actionable()));
    $this->assertSame(['a', 'b', 'c'], $report->keys());
    $this->assertNull($report->byKey('zzz'));
}
// tests/Feature/Llm/LlmBindingTest.php
public function test_default_binding_is_disabled_client(): void
{
    $this->expectExceptionObject(new LlmUnavailableException(LlmFailureReason::Disabled));
    app(LlmClientInterface::class)->interpretGoal('x', [], []);
}
public function test_outage_switch_reads_session_and_config(): void
{
    $switch = app(LlmOutageSwitch::class);
    $this->assertFalse($switch->isForced());
    $switch->setForced(true);
    $this->assertTrue($switch->isForced());
    config(['llm.force_failure' => true]); $switch->setForced(false);
    $this->assertTrue($switch->isForced());
}
public function test_fake_client_returns_scripted_results_and_failures(): void
{
    $fake = FakeLlmClient::bind()->failWith(LlmFailureReason::Transport, 'personalizePath');
    // interpretGoal unconfigured -> Disabled; personalizePath -> Transport; calls() counts both
}
```

- [ ] **Step 2: Run them and see them fail**: `php artisan test --filter='SkillLevelTest|DtoRoundTripTest|GapReportTest|LlmBindingTest'`, expecting class-not-found errors.
- [ ] **Step 3: Implement** every enum, DTO and LLM-layer class exactly as `00-contracts.md` describes. DTO `fromArray` takes enum values as strings. Register `App\Providers\LlmServiceProvider::class` in `bootstrap/providers.php`. `LlmOutageSwitch` is a scoped singleton reading `session('llm_outage')`.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(domain): enums, DTO contracts and LLM interface" -m "Decision: D1"`

### Task 3: Schema, models and factories

**Files:**
- Create: `database/migrations/2026_12_14_000100_create_skills_table.php`, `database/migrations/2026_12_14_000200_create_learners_table.php`, `database/migrations/2026_12_14_000300_create_learner_skills_table.php`, `database/migrations/2026_12_14_000400_create_skill_proposals_table.php`, `database/migrations/2026_12_14_000500_create_goals_table.php`, `database/migrations/2026_12_14_000600_create_goal_requirements_table.php`, `database/migrations/2026_12_14_000700_create_learning_paths_table.php`, `database/migrations/2026_12_14_000800_create_learning_steps_table.php`
- Create: `app/Models/Skill.php`, `app/Models/Learner.php`, `app/Models/LearnerSkill.php`, `app/Models/SkillProposal.php`, `app/Models/Goal.php`, `app/Models/GoalRequirement.php`, `app/Models/LearningPath.php`, `app/Models/LearningStep.php`
- Create: `database/factories/SkillFactory.php`, `database/factories/LearnerFactory.php`, `database/factories/LearnerSkillFactory.php`, `database/factories/SkillProposalFactory.php`, `database/factories/GoalFactory.php`, `database/factories/GoalRequirementFactory.php`, `database/factories/LearningPathFactory.php`, `database/factories/LearningStepFactory.php`
- Modify: `.worklog/README.md`
- Test: `tests/Feature/Models/SchemaTest.php`

**Interfaces:**
- Consumes: BASE Task 2 (`SkillLevel`, `GapStatus`, `RequirementSource`, `InterpretationMode` and the other enums)
- Produces: `Skill`, `Learner`, `Learner::currentGoal`, `LearnerSkill`, `SkillProposal`, `Goal`, `Goal::activePath`, `GoalRequirement`, `LearningPath`, `LearningStep`, the eight tables, the eight factories, worklog entries `D2`, `D3`, `D6`

- [ ] **Step 1: Write the failing tests** in `tests/Feature/Models/SchemaTest.php`:
  - `test_skill_keeps_explicit_id_and_parent`: creating `Skill` id 4 "Laravel" with parent 1 "PHP" gives `parent->name === 'PHP'` and `children` of 1 containing 4.
  - `test_enum_casts_round_trip`: a `LearnerSkill` level reads back as `SkillLevel::Unknown`. A `GoalRequirement` status reads back as `GapStatus::Excluded` and source as `RequirementSource::Added`. A `LearningPath` mode reads back as `PathGenerationMode::BasicFallback`.
  - `test_learner_current_goal_prefers_latest_open_goal`: one completed and one draft goal give the draft.
  - `test_goal_active_path_and_ordered_steps`: steps created with sort_order 2, 1 come back from `steps` as 1, 2. `activePath()` ignores a completed path.
  - `test_learner_skill_label_uses_custom_name_without_skill`.
  - `test_deleting_learner_cascades_to_owned_rows`.
- [ ] **Step 2: Run** `php artisan test --filter=SchemaTest` and expect it to fail.
- [ ] **Step 3: Implement** migrations per engineering spec §4 plus the additions in `00-contracts.md` § Models. Foreign keys are `constrained()->cascadeOnDelete()` from learner-owned rows and `nullOnDelete()` to `skills`. `skills.id` is an unsigned integer primary key that accepts explicit ids. Write models with `$fillable`, enum `casts()`, the relations and the helper methods named in Produces, plus factories.
- [ ] **Step 4: Worklog** (D9): add entries `### D2. ...`, `### D3. ...` and `### D6. ...` to `.worklog/README.md`, sourced from engineering spec §3.1, §3.2 and §3.5. Follow the same field layout as D1, 12–16 lines each, total under 200 lines.
- [ ] **Step 5: Run** `composer check` and expect it green.
- [ ] **Step 6: Commit**: `git commit -m "feat(db): schema, models and factories; worklog D2 D3 D6" -m "Decision: D1"`

### Task 4: Catalog import, skill graph, matcher and seeded learners

**Files:**
- Create: `app/Services/Catalog/SkillCatalogImporter.php`, `app/Services/Catalog/SkillGraphService.php`, `app/Services/Catalog/SkillMatcher.php`
- Create: `app/Console/Commands/ImportSkillCatalog.php`
- Create: `database/seeders/SkillCatalogSeeder.php`, `database/seeders/LearnerSeeder.php`
- Modify: `database/seeders/DatabaseSeeder.php`
- Test: `tests/Feature/Catalog/SkillCatalogImporterTest.php`, `tests/Feature/Catalog/SkillGraphServiceTest.php`, `tests/Feature/Catalog/SkillMatcherTest.php`, `tests/Feature/Catalog/LearnerSeederTest.php`

**Interfaces:**
- Consumes: BASE Task 3 (`Skill`, `Learner`, `LearnerSkill`)
- Produces: `SkillCatalogImporter::import`, `SkillGraphService`, `SkillMatcher::findInText`, `SkillMatcher::findByName`, `SkillMatcher::ALIASES`, `SkillCatalogSeeder`, `LearnerSeeder`, `DatabaseSeeder`, the `catalog:import` artisan command

- [ ] **Step 1: Write the failing tests**:
  - `test_imports_all_100_skills_with_original_ids`: the count is 100, `Skill::find(4)->name === 'Laravel'`, `parent_id === 1`, `is_catalog` is true.
  - `test_import_is_idempotent`: importing twice still gives 100 rows and the same names.
  - `test_graph_parent_children_ancestors_related`: Laravel's parent is PHP, PostgreSQL's ancestors are [SQL], MySQL is in PostgreSQL's related list, `hasRelationships` is false for a new non-catalog skill without parent or children.
  - `test_matcher_finds_names_and_aliases`: `findInText('Built REST APIs with Django and SQL; some Postgres')` returns names {REST API, Django, SQL, PostgreSQL}. `'JavaScript'` does not match `Java`, because matching is whole-word. `findByName('laravel')->id === 4`.
  - `test_seeder_creates_two_fictional_learners`: slugs `django-api-builder` and `api-consumer` with skills and levels exactly as in `00-contracts.md`. Running `DatabaseSeeder` twice does not duplicate them.
- [ ] **Step 2: Run** `php artisan test --filter=Catalog` and expect it to fail.
- [ ] **Step 3: Implement** the three services, the `catalog:import` command (prints the count) and the seeders. `DatabaseSeeder` calls `SkillCatalogSeeder` then `LearnerSeeder` and nothing else.
- [ ] **Step 4: Run** `composer check` and `php artisan migrate:fresh --seed --database=sqlite` on a temporary database file, and expect both green.
- [ ] **Step 5: Commit**: `git commit -m "feat(catalog): import skills.json, graph, matcher, fictional learners" -m "Decision: D3" -m "Decision: D2"`. Put each trailer on its own line.

### Task 5: App shell, learner switcher and LLM outage toggle

**Files:**
- Modify: `routes/web.php`
- Create: `routes/web/learners.php`
- Create: `app/Support/CurrentLearner.php`, `app/Exceptions/NoLearnerSelectedException.php`, `app/Http/Middleware/EnsureLearnerSelected.php`
- Modify: `bootstrap/app.php`
- Create: `app/Http/Controllers/HomeController.php`, `app/Http/Controllers/LearnerController.php`, `app/Http/Controllers/LlmOutageController.php`, `app/Http/Requests/StoreLearnerRequest.php`
- Create: `resources/views/layouts/app.blade.php`, `resources/views/components/alert.blade.php`, `resources/views/components/badge.blade.php`, `resources/views/components/card.blade.php`, `resources/views/home.blade.php`, `resources/views/learners/index.blade.php`
- Delete: `resources/views/welcome.blade.php`
- Create: `public/css/app.css`
- Modify: `tests/Feature/ExampleTest.php`
- Test: `tests/Feature/Shell/LearnerSwitchTest.php`, `tests/Feature/Shell/LlmOutageToggleTest.php`

**Interfaces:**
- Consumes: BASE Task 3 (`Learner`), BASE Task 2 (`LlmOutageSwitch`)
- Produces: `CurrentLearner`, `NoLearnerSelectedException`, the `learner` middleware alias, `layouts.app`, the `x-alert`, `x-badge` and `x-card` components, `public/css/app.css`, `routes/web.php`, `GET /`, `GET /learners`, `POST /learners`, `POST /learners/{learner}/switch`, `POST /llm/outage`

- [ ] **Step 1: Write the failing tests**:
  - `test_home_redirects_to_learner_picker_without_selection`: `get('/')` redirects to `route('learners.index')`.
  - `test_switching_learner_sets_session_and_shows_name`: after seeding, `post(route('learners.switch', $builder))` then `get('/')` shows "Django API Builder". The dashboard shows "Import a CV", or the profile and goal summary once those exist.
  - `test_create_blank_learner`: `post(route('learners.store'), ['display_name' => 'Test Learner'])` creates a learner with a unique slug and selects it. An empty name fails validation.
  - `test_outage_toggle_flips_badge`: `post(route('llm.outage'))` then `get('/')` shows "LLM: simulated outage". A second post shows "LLM: off", because tests run with `LLM_ENABLED=false`.
  - `test_feature_route_files_are_loaded`: `Route::has('learners.index')` and `Route::has('llm.outage')` are true. Both are defined only in `routes/web/learners.php`, which only the glob loader requires.
  - Update `ExampleTest` to expect a redirect from `/`.
- [ ] **Step 2: Run** `php artisan test --filter=Shell` and expect it to fail.
- [ ] **Step 3: Implement**. `routes/web.php` does `foreach (glob(__DIR__.'/web/*.php') ?: [] as $file) { require $file; }` in sorted order. Register the `learner` alias and render `NoLearnerSelectedException` as a redirect in `bootstrap/app.php`. The layout and CSS follow `00-contracts.md` § UI kit. The CSS is plain and self-contained, readable at 360 px and 1280 px, with no external fonts or CDNs. The dashboard links to `profile.import`, `goals.create` and `path.show` only when `Route::has()` is true, so it renders before the feature plans exist.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(ui): app shell, learner switcher, LLM outage toggle" -m "Decision: D2"`
