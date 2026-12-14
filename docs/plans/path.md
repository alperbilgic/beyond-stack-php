# PATH: Learning path, progress and revisions Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Read `docs/plans/00-contracts.md` and `docs/decisions.md` (D5, D6, D16) first.

**Goal:** Product spec journeys §4–§5. Experience-aware exercises come from the confirmed gap (personalized by the LLM, or a labeled basic path), alongside progress (complete, next, time left, completion summary) and revisions (preview, then apply, keeping completed credit).

**Architecture:** `BasicPathGenerator` (deterministic, from the capability library), `PathGenerationService` (LLM, then validation, then fallback, then persistence), `ProgressService`, `PathRevisionService`. Path page, revision preview page and retry.

**Tech Stack:** Laravel, Blade, DB transactions.

**Spec:** `docs/product-spec.md` §4–§5, `docs/engineering-spec.md` §3.4–§3.5.

## Global Constraints

See `docs/plans/00-contracts.md`. The label is exactly `Basic path (LLM unavailable)`, and the button is exactly **Retry personalization**.

## Review Focus

Item 3 (wrong LLM output) is tested in Task 1. Item 4 (repeated complete or apply) is tested in Tasks 2 and 3. Item 1 (cross-learner step ids) is tested in Task 2.

---

### Task 1: Basic path generator and path generation service

**Files:**
- Create: `app/Services/Path/BasicPathGenerator.php`, `app/Services/Path/PathGenerationService.php`, `app/Services/Path/PlannedStepValidator.php`
- Test: `tests/Feature/Path/BasicPathGeneratorTest.php`, `tests/Feature/Path/PathGenerationServiceTest.php`

**Interfaces:**
- Consumes: CAP Task 1 (`CapabilityLibrary::get`, `CapabilityLibrary::genericFor`, `CapabilityLibrary::customFor`, `ExerciseTemplate`), BASE Task 3 (`Goal`, `LearningPath`, `LearningStep`, `Learner`), BASE Task 2 (`GapReport`, `GapItem`, `PlannedStep`, `PersonalizedPathResult`, `LearnerContext`, `GoalContext`, `LlmClientInterface`, `FakeLlmClient`)
- Produces: `BasicPathGenerator::generate`, `PathGenerationService::candidate`, `PathGenerationService::generate`, `PlannedStepValidator::validate`

- [ ] **Step 1: Write the failing tests**. Build `GapReport` DTOs by hand: this task does not depend on GAP.
  - `test_builder_starts_with_port_exercise`: with `http:request-basics` `CarriesOver` and `laravel:list-endpoint` `NeedsPractice`, the first step's title is "Port a list endpoint you have written before", its exercise "Create GET /tasks in Laravel.", its criterion "A request returns two example tasks as JSON.", and 20 minutes. The rationale names the evidence (for example "Django"). No step has `http:request-basics`.
  - `test_consumer_starts_with_intro`: with `http:request-basics` `NeedsPractice`, the first step is the intro ("Call a sample endpoint and identify the request method, status and JSON body"), and the second is the list endpoint practice variant.
  - `test_uncertain_skipped_question_gives_optional_intro`: `Uncertain` with answer "skipped" gives the intro step with `isOptional` true and a title starting "Optional: ".
  - `test_excluded_and_carried_items_get_no_steps`.
  - `test_custom_target_step_uses_stated_outcome`: a custom item gives a step whose exercise quotes the goal outcome, with outcome key `custom:htmx`.
  - `test_order_follows_prerequisites`: request basics, list, create, auth.
  - `test_basic_result_mode_and_reason`: mode `BasicFallback`, the given reason.
  - `test_service_uses_llm_when_valid`: `willPersonalize(valid)` gives a persisted path with mode `Personalized` and the steps in order with `outcome_key`.
  - `test_service_falls_back_on_failure_and_invalid_output`: `failWith(Transport)` gives mode `BasicFallback` with `fallback_reason` `transport`. An LLM step with an outcome key not in the gap, or with 0 minutes, also gives a basic path, and nothing from the LLM is persisted.
  - `test_generate_is_idempotent_per_goal`: a second `generate` returns the same active path id.
  - `test_total_minutes_is_sum_of_steps`.
- [ ] **Step 2: Run** `php artisan test --filter='BasicPathGeneratorTest|PathGenerationServiceTest'` and expect it to fail.
- [ ] **Step 3: Implement**. Variant choice per actionable item:
  - Port, when the capability has one and `http:request-basics` is `CarriesOver`. Its rationale renders `{evidence}` from that item.
  - Intro, for `http:request-basics` itself.
  - Practice otherwise.
  - Role and Stack goals also get the generic practice capability for each target skill not covered by a matched capability, capped at 30 minutes each.
  - `goalRequirementId` links each step to its requirement.

  `PlannedStepValidator` rejects keys outside `GapReport::keys()`, minutes outside 1–240 and empty fields. `generate` persists in one transaction.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(path): basic path generator and LLM path generation with fallback" -m "Decision: D5" -m "Decision: D6"`

### Task 2: Path page and progress

**Files:**
- Create: `routes/web/path.php`
- Create: `app/Services/Path/ProgressService.php`
- Create: `app/Http/Controllers/PathController.php`, `app/Http/Controllers/StepController.php`
- Create: `resources/views/path/show.blade.php`
- Test: `tests/Feature/Path/ProgressServiceTest.php`, `tests/Feature/Path/PathPageTest.php`

**Interfaces:**
- Consumes: PATH Task 1 (`PathGenerationService`), BASE Task 5 (`layouts.app`, `CurrentLearner`), BASE Task 3 (`LearningPath`, `LearningStep`), BASE Task 2 (`ProgressSummary`)
- Produces: `ProgressService::complete`, `ProgressService::summary`, `GET /goals/{goal}/path`, `POST /steps/{step}/complete`, `path/show.blade.php`

- [ ] **Step 1: Write the failing tests**:
  - `test_summary_counts_next_and_remaining`: 3 steps (20, 30, 40) with the first complete give `nextStepId` = the second, `remainingMinutes` 70, `totalMinutes` 90.
  - `test_completing_last_step_closes_path_and_goal`: path `Completed`, goal `Completed`, `isComplete` true.
  - `test_complete_is_idempotent`: `completed_at` is unchanged on a second call.
  - `test_optional_steps_do_not_block_completion`: optional steps are excluded from `remainingMinutes`, and the path completes when all non-optional steps are done.
  - `test_path_page_shows_first_actionable_step_and_total_time`: shows the step's skill, exercise, why now, estimate and completion criterion, the total estimated time, and "What counted toward this goal" listing carried items with evidence.
  - `test_basic_path_label_and_retry_button`: `BasicFallback` shows "Basic path (LLM unavailable)" and a **Retry personalization** button, rendered only when `Route::has('path.retry')`.
  - `test_mark_complete_then_return_shows_next`: posting `steps.complete` redirects to `path.show`. The page shows the completed step, the next exercise and the time left.
  - `test_completion_summary_lists_accomplishments`.
  - `test_other_learners_step_and_goal_are_404`.
- [ ] **Step 2: Run** `php artisan test --filter='ProgressServiceTest|PathPageTest'` and expect it to fail.
- [ ] **Step 3: Implement** the service, routes and view. A step's **Mark complete** form says "Check the criterion first: <criterion>".
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(path): path page, step completion and progress summary" -m "Decision: D6"`

### Task 3: Path revision service with retained credit

**Files:**
- Create: `app/Services/Path/PathRevisionService.php`
- Test: `tests/Feature/Path/PathRevisionServiceTest.php`

**Interfaces:**
- Consumes: PATH Task 1 (`PathGenerationService::candidate`), BASE Task 3 (`LearningPath`, `LearningStep`), BASE Task 2 (`PathRevisionPreview`, `RevisedStep`)
- Produces: `PathRevisionService::preview`, `PathRevisionService::apply`

- [ ] **Step 1: Write the failing tests**:
  - `test_adding_auth_keeps_completed_list_endpoint`: the existing path has `laravel:list-endpoint` completed and `laravel:create-endpoint` pending. A candidate with list, create and auth gives `retainedCompletedStepIds` = [list id], `added` = [auth], and no removed. After `apply`, the list step is still `Completed` with the same id and `completed_at`, and the auth step is `Pending`.
  - `test_changed_pending_step_is_revised`: a different exercise text for the same key gives one `RevisedStep`. Apply updates it in place.
  - `test_pending_step_absent_from_candidate_is_removed`.
  - `test_completed_step_with_dropped_outcome_is_listed_removed_but_kept_completed`: its credit is preserved in history and its status stays `Completed`, but it moves to the end and is marked "no longer part of this goal".
  - `test_basic_to_personalized_retains_completion`: a completed basic step and a personalized candidate with the same key keep their completion, and the path mode becomes `Personalized`.
  - `test_apply_is_idempotent_and_recomputes_total_and_status`.
  - `test_empty_preview_when_nothing_changes`.
- [ ] **Step 2: Run** `php artisan test --filter=PathRevisionServiceTest` and expect it to fail.
- [ ] **Step 3: Implement**. Match steps by `outcome_key`. `apply` runs in a transaction. It reorders by candidate order with completed steps in their candidate position, then sets the path mode and `fallback_reason` from the candidate. It recomputes the total and sets the status back to `Active` when pending steps exist.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(path): revision preview and apply with retained completion credit" -m "Decision: D6"`

### Task 4: Revision screens, goal change, retry personalization, plus walkthroughs 6 and 7

**Files:**
- Create: `routes/web/revisions.php`
- Create: `app/Http/Controllers/RevisionController.php`, `app/Http/Controllers/GoalEditController.php`, `app/Http/Requests/UpdateGoalRequest.php`
- Create: `resources/views/revisions/preview.blade.php`, `resources/views/goals/edit.blade.php`
- Modify: `app/Http/Controllers/GapController.php`
- Test: `tests/Feature/Path/RevisionFlowTest.php`, `tests/Feature/Acceptance/Walkthrough6Test.php`, `tests/Feature/Acceptance/Walkthrough7Test.php`

**Interfaces:**
- Consumes: PATH Task 3 (`PathRevisionService`), PATH Task 2 (`GET /goals/{goal}/path`), GAP Task 3 (`GapController`, `POST /goals/{goal}/path`), GOAL Task 1 (`GoalService::updateOutcome`)
- Produces: `POST /goals/{goal}/path/retry`, `GET /goals/{goal}/revision`, `POST /goals/{goal}/revision`, `GET /goals/{goal}/edit`, `PUT /goals/{goal}`

- [ ] **Step 1: Write the failing tests**:
  - `RevisionFlowTest`:
    - `test_goal_change_previews_before_applying`: `PUT goals.update` with the outcome plus " with authentication" redirects to `revision.preview`. The preview lists Added (auth), Retained (completed list endpoint) and any Revised or Removed, using `.diff-*` classes. Nothing has changed in the database yet.
    - `test_apply_revision_redirects_to_path`.
    - `test_gap_change_on_active_goal_goes_through_preview`: **Build my path** on an `Active` goal with a path redirects to `revision.preview`, not to a new path.
    - `test_empty_preview_says_no_changes`.
    - `test_retry_personalization_previews_personalized_candidate`.
    - `test_stale_preview_is_recomputed_on_apply`: apply recomputes the candidate and does not trust form data.
  - `Walkthrough6Test` (product walkthrough 6): complete the list endpoint step, return and see the next step. Add authentication to the goal, preview, apply, and find the completed endpoint exercise alongside the new auth work.
  - `Walkthrough7Test` (product walkthrough 7): turn the outage on and describe a goal: the text is kept and the outcome and skills are defined manually. Build the path with the outage on: it is labeled `Basic path (LLM unavailable)`. Complete the first basic exercise. Turn the outage off and bind `FakeLlmClient` with a valid personalized result. Press **Retry personalization**, preview and apply: the completed step still counts and the mode is `Personalized`.
- [ ] **Step 2: Run** `php artisan test --filter='RevisionFlowTest|Walkthrough6Test|Walkthrough7Test'` and expect it to fail.
- [ ] **Step 3: Implement**. `revision.preview` recalculates the gap (`GapService::recalculate`), builds `PathGenerationService::candidate` and calls `PathRevisionService::preview`. The `source` query parameter is one of goal, gap, retry or review and only sets the heading. `revision.apply` recomputes and applies. In `GapController::buildPath`, an existing active path redirects to `revision.preview`.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(path): revision preview flow, goal change, retry personalization; walkthroughs 6 and 7" -m "Decision: D6" -m "Decision: D5"`
