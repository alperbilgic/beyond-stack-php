# GOAL: Choose what to learn Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Read `docs/plans/00-contracts.md` and `docs/decisions.md` (D12, D16) first.

**Goal:** Product spec journey §2. **Choose skills I want to learn** (catalog picker with "I know this" and "I want to learn this") or **Describe my goal** both lead to one editable, observable outcome. A concrete outcome goes straight to the gap preview. An LLM failure keeps the learner's text and goes manual.

**Architecture:** `GoalInterpreter` (LLM, then validation, then the capability-library fallback) and `GoalService` (persistence). Controllers and views for the two entry routes and the outcome edit page.

**Tech Stack:** Laravel, Blade, Form Requests.

**Spec:** `docs/product-spec.md` §2, `docs/engineering-spec.md` §3.4, decision D16.

## Global Constraints

See `docs/plans/00-contracts.md`. The original goal text (`goals.raw_input`), the agreed outcome and the scope notes are always saved, so the learner can revisit them.

## Review Focus

Item 1 (cross-learner goal ids) is tested in Task 2.

---

### Task 1: Goal interpretation with fallback and goal persistence

**Files:**
- Create: `app/Services/Goals/GoalInterpreter.php`, `app/Services/Goals/GoalService.php`
- Test: `tests/Feature/Goals/GoalInterpreterTest.php`, `tests/Feature/Goals/GoalServiceTest.php`

**Interfaces:**
- Consumes: CAP Task 1 (`CapabilityLibrary::suggestOutcomeForSkills`, `CapabilityLibrary::isConcreteOutcome`), BASE Task 4 (`SkillMatcher::findInText`, `SkillCatalogSeeder`), BASE Task 3 (`Goal`, `Learner`, `LearnerSkill`), BASE Task 2 (`GoalInterpretationResult`, `GoalContext`, `LlmClientInterface`, `FakeLlmClient`, `InterpretationMode`)
- Produces: `GoalInterpreter::interpret`, `GoalService::createFromSkills`, `GoalService::createFromDescription`, `GoalService::updateOutcome`, `GoalService::context`

- [ ] **Step 1: Write the failing tests**:
  - `test_llm_off_laravel_gets_basic_suggestion`: with `interpret('I want to learn Laravel', [Laravel])`, `suggestedOutcome` is "Build a Laravel API that lists tasks and accepts a new task.", mode is `Basic`, `fallbackReason` is `Disabled`, `isConcrete` is false, `targetSkillIds` is [4], and `goalType` is `Stack`.
  - `test_concrete_goal_is_detected_and_kept`: "Build a Laravel API that lists tasks" gives `isConcrete` true, `suggestedOutcome` equal to the input, and `goalType` `Project`.
  - `test_role_goal_type`: "Become a backend developer" gives `Role`. The raw text is kept in `rawGoal`, so the long-term ambition survives.
  - `test_llm_result_used_when_valid`: `willInterpret(...)` gives mode `Llm`.
  - `test_llm_failure_keeps_text_and_still_offers_basic_suggestion`: `failWith(ForcedOutage)` keeps `rawGoal`, gives mode `Basic` when the library recognizes the goal, else mode `Manual` with `suggestedOutcome` null.
  - `test_create_from_skills_records_known_and_target`: known ids become `LearnerSkill` rows with intent `Known` and level `Unknown`, unless the learner already has one. Target ids are stored as goal requirements with source `Target` and `capability_key` `skill:<slug>`, status `NeedsPractice` until GAP recalculates. The goal is `Draft`, `raw_input` is the selected skill names joined, and the outcome is the suggestion.
  - `test_a_known_skill_can_also_be_a_target`: the same skill id in both lists gives one Known learner skill and one target requirement.
  - `test_create_from_description_saves_raw_input_and_mode`.
  - `test_update_outcome_saves_outcome_and_scope`.
- [ ] **Step 2: Run** `php artisan test --filter=Goals` and expect it to fail.
- [ ] **Step 3: Implement**. `interpret` calls `LlmClientInterface::interpretGoal` with the catalog as `list<array{id,name,parent_id}>`. On `LlmUnavailableException` it builds the result from the library: `isConcreteOutcome` decides concreteness, `suggestOutcomeForSkills` (using the selected skills, or `SkillMatcher::findInText` on the raw text) gives the suggestion. Goal type: "become", "role", "developer", "engineer" or "job" give Role. A concrete outcome gives Project. Otherwise Stack. `GoalService` persists `interpretation_mode` and `fallback_reason`.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(goals): goal interpretation with library fallback and goal persistence" -m "Decision: D4" -m "Decision: D5"`

### Task 2: Goal entry and outcome screens

**Files:**
- Create: `routes/web/goals.php`
- Create: `app/Http/Controllers/GoalController.php`, `app/Http/Requests/StoreGoalSkillsRequest.php`, `app/Http/Requests/DescribeGoalRequest.php`, `app/Http/Requests/UpdateOutcomeRequest.php`
- Create: `resources/views/goals/create.blade.php`, `resources/views/goals/outcome.blade.php`
- Test: `tests/Feature/Goals/GoalFlowTest.php`

**Interfaces:**
- Consumes: GOAL Task 1 (`GoalInterpreter`, `GoalService`), BASE Task 5 (`CurrentLearner`, `layouts.app`)
- Produces: `GET /goals/new`, `POST /goals/skills`, `POST /goals/describe`, `GET /goals/{goal}/outcome`, `PUT /goals/{goal}/outcome`

- [ ] **Step 1: Write the failing tests**:
  - `test_create_page_has_two_actions`: the primary button is "Choose skills I want to learn" and the secondary is "Describe my goal". The catalog list shows both intent choices for each skill.
  - `test_choose_laravel_then_edit_outcome`: posting `target_skill_ids=[4]` redirects to `goals.outcome`, which shows the suggestion pre-filled in an editable field. `PUT` with an edited outcome saves it and redirects to `route('gap.show', $goal)` when that route exists, else back to `goals.outcome` with status "Outcome saved".
  - `test_concrete_description_skips_outcome_page`: posting "Build a Laravel API that lists tasks" redirects straight to `gap.show` when it exists.
  - `test_llm_outage_shows_manual_route`: with the outage switch on, describing a goal shows "The AI assistant is unavailable. Your text is kept: write the outcome and choose the skills yourself." The raw text is visible, the outcome field and the skill picker are editable, and a recognized goal shows the "Basic suggestion (LLM unavailable)" label.
  - `test_reopen_goal_shows_original_and_outcome`.
  - `test_other_learners_goal_is_404`.
  - `test_empty_inputs_fail_validation`: no skills selected, an empty description, or an outcome over 500 characters.
- [ ] **Step 2: Run** `php artisan test --filter=GoalFlowTest` and expect it to fail.
- [ ] **Step 3: Implement** the routes from `00-contracts.md` and the views. The outcome page shows the original goal (read-only), the editable outcome, the scope notes and the selected skills. Bind `{goal}` through `CurrentLearner::require()->goals()`.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(goals): choose skills or describe a goal, editable outcome" -m "Decision: D4"`
