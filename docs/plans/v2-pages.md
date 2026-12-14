# PAGES: Guided path stepper, target-first dashboard and gap, all-page polish Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Read `docs/v2-ux-spec.md` §2.5, §3, §5, `docs/plans/00-contracts.md` (§ UI kit, § V2 contracts) and `docs/decisions.md` (D7, D16, D21, D22, D23) first.

**Goal:** Spec V2 features 1 (UI), 2 and 4 (pages). Every page uses the SHELL design system; the path page becomes a guided stepper; the dashboard and gap page lead with the target.

**Architecture:** Four parallel tasks with disjoint files (D23). Each restyles its pages with SHELL's tokens, classes and components and keeps every behavior. No task edits the layout, `app.css` or shared components (SHELL owns them); page-specific CSS goes in `@push('styles')`.

**Tech Stack:** Blade, page-local CSS, minimal inline vanilla JS (path checklist only).

**Spec:** `docs/v2-ux-spec.md` §2.5, §3, §5, §7.

## Global Constraints

See `docs/plans/00-contracts.md`. Applies to all four tasks:

- Do not edit a test file outside your Files block. Every other test keeps passing unchanged, so keep every string, element id, `data-*` hook, form field name, form action and route that any existing test asserts (`Walkthrough2Test`–`Walkthrough7Test`, `GoalFlowTest`, `RevisionFlowTest` and the rest). If one truly has to change, ask before changing it (`fr ask`).
- Locked V1 copy stays verbatim: `Basic path (LLM unavailable)`, **Retry personalization**, `Basic suggestion (LLM unavailable)`, the D21 fallback notice and link, `diff-added` / `diff-retained` hooks, the `preview` input.
- All output escaped with `{{ }}`. Every flow works with JavaScript off.
- Responsive at 360px and 1280px; AA contrast with the SHELL tokens.

## Review Focus

1. A legacy step (`instructions` null) renders its mission and criterion with no empty `<ol>` and no invented actions.
2. Blocked or corrupt `localStorage` (throws, or holds `"x"` or out-of-range indices) never breaks the path page; the checklist just starts empty.
3. A learner with no goal, a draft goal, a goal with no path, a completed path with open optional exercises: the dashboard renders each without a 500 and keeps each CTA.
4. A gap with zero items in some of the four states renders the others without empty headings that mislead.
5. The daily budget focus still computes before the visit is recorded ("Welcome back" survives), and step estimates and statuses are unchanged by display.

---

### Task 1: V2-4a: Guided path stepper and revision preview

**Files:**
- Modify: `resources/views/path/show.blade.php`
- Modify: `resources/views/revisions/preview.blade.php`
- Modify: `resources/views/budget/_form.blade.php`, `resources/views/budget/_focus.blade.php`
- Test: `tests/Feature/Path/PathPageTest.php`, `tests/Feature/Budget/DailyBudgetTest.php`
- Test: `tests/Feature/Acceptance/Walkthrough1Test.php`, `tests/Feature/Acceptance/Walkthrough5Test.php`

**Interfaces:**
- Consumes: `ProgressBarComponent`, `LearningStep::instructionList(): list<string>`, `LearningStep::instructionsDigest(): string`, `RevisionController revisedItems instructionsChanged`
- Produces: `NextExerciseHooks`: `#next-exercise` (`data-step-mission`, `data-step-instructions`, `data-step-criterion`, `data-step-rationale`, `data-step-complete-form`)

- [ ] **Step 1: Write the failing tests** in `PathPageTest`: `test_next_exercise_has_mission_instructions_criterion_and_form_hooks` (the five hooks inside `#next-exercise`; `[data-step-instructions]` is an `<ol>` with one `<li>` per stored instruction, in order); `test_legacy_step_renders_without_instruction_list` (instructions null: no `[data-step-instructions]`, mission and criterion present); `test_checklist_key_uses_learner_path_step_and_digest` (the `<ol>` carries `data-checklist-key="{learnerId}:{pathId}:{stepId}:{digest}"`); `test_done_when_sits_above_mark_complete` (`assertSeeInOrder(['Done when', 'Mark complete'])` inside `#next-exercise`); `test_completed_steps_collapse_and_upcoming_show_skill_and_minutes` (completed steps inside `<details>`, upcoming show skill label and minutes); `test_optional_exercises_stay_actionable_after_required_done`. Add to the revision preview coverage in `PathPageTest`: `test_preview_shows_old_and_new_instructions_for_a_revised_step`. In `DailyBudgetTest` add `test_focus_and_welcome_back_render_in_the_stepper`. Update `Walkthrough1Test` and `Walkthrough5Test` markup lookups to the hooks (`[data-step-mission]` for the prompt, `[data-step-rationale]` for the reason, the `h3` title) and keep every asserted phrase and behavior check verbatim.
- [ ] **Step 2: Run** `php artisan test --filter='PathPageTest|DailyBudgetTest|Walkthrough1Test|Walkthrough5Test'` and expect the new tests to fail.
- [ ] **Step 3: Implement the path page.** Top: agreed outcome, mode badge (with the locked basic label and **Retry personalization**), `<x-progress-bar>` from the progress summary. `#next-exercise` spotlight: `h3` title, target skill badge, mission (`data-step-mission`), the `<ol data-step-instructions>` when `instructionList()` is non-empty, **Why now** rationale (`data-step-rationale`), a distinct **Done when** callout (`data-step-criterion`) directly above the **Mark complete** form (`data-step-complete-form`). Below, the vertical stepper: completed steps in `<details>`, the active step expanded, upcoming steps with skill and minutes, optional exercises still completable. Budget focus partial keeps its position above the next step.
- [ ] **Step 4: Implement the checklist** as progressive enhancement: JS adds one `<input type="checkbox">` with a visible `<label>` per `<li>`, stores a JSON array of checked integer indices under `bs-checklist:` + `data-checklist-key`, validates what it reads (array of in-range integers) and wraps every storage call in `try/catch`. No JS: the plain numbered `<ol>`.
- [ ] **Step 5: Implement the revision preview** with SHELL components: added / removed / revised / retained sections keep `diff-*` hooks and the `preview` input; a revised step with `instructionsChanged` shows the old list (`step->instructionList()`) and the new list (`replacement->instructions`) side by side. Restyle `budget/_form` and `budget/_focus` without changing fields or copy.
- [ ] **Step 6: Run** `composer check` and expect it green.
- [ ] **Step 7: Commit**: `git commit -m "feat(path): guided stepper with micro-step checklist and instruction diffs" -m "Decision: D1" -m "Decision: D6" -m "Decision: D7"`

### Task 2: V2-4b: Target-first dashboard and learner list

**Files:**
- Modify: `app/Http/Controllers/HomeController.php`
- Modify: `resources/views/home.blade.php`, `resources/views/learners/index.blade.php`
- Test: `tests/Feature/Shell/LearnerSwitchTest.php`

**Interfaces:**
- Consumes: `ProgressBarComponent` (with the V1 `ProgressService::summary` and `RequirementSource`)
- Produces: `home view data progressSummary targetSkillLabels topKnownSkillLabels` (`?ProgressSummary`, `list<string>`, `list<string>` of at most 6)

- [ ] **Step 1: Write the failing tests** in `LearnerSwitchTest`: `test_dashboard_leads_with_goal_target_skills_and_next_exercise` (`assertSeeInOrder([agreed outcome, a target skill label, 'Next exercise', profile card heading])`); `test_target_labels_fall_back_to_outcome_requirements` (a concrete described goal with no `Target` requirement lists its non-excluded outcome requirement labels, deduplicated); `test_profile_card_shows_count_and_at_most_six_known_skills` (8 known skills: "8 skills in your profile." style count line stays as today, 6 pills, link to `profile.show`); `test_dashboard_progress_matches_path_page` (same completed / required total / minutes left as `ProgressService::summary`). Keep every existing assertion.
- [ ] **Step 2: Run** `php artisan test --filter=LearnerSwitchTest` and expect the new tests to fail.
- [ ] **Step 3: Implement** `HomeController` computing the three values: `progressSummary` from the active or completed path via `ProgressService::summary`, `targetSkillLabels` from `RequirementSource::Target` requirements (skill name, else custom name), falling back to non-excluded `Outcome` requirements, deduplicated in order; `topKnownSkillLabels` the first 6 known `LearnerSkill` labels by level rank then name. Hero card: outcome, target badges, progress bar, next exercise with CTA to `path.show`; draft goal CTA, no-path CTA, completed state and open optional exercises stay. Profile as a compact secondary card. Restyle `learners/index` (list, create form, switch buttons unchanged).
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(home): target-first dashboard with progress and compact profile" -m "Decision: D1" -m "Decision: D4"`

### Task 3: V2-4c: Target-first gap page

**Files:**
- Modify: `resources/views/gap/show.blade.php`
- Test: `tests/Feature/Gap/GapPageTest.php`

**Interfaces:**
- Consumes: `V2 CSS tokens` (with the V1 `GapReport` and `GapStatus`)
- Produces: `gap page sections` (`#gap-to-practice`, `#gap-needs-clarification`, `#gap-covered`, `#gap-out-of-scope`, `#learning-target-summary`)

- [ ] **Step 1: Write the failing tests** in `GapPageTest`: `test_learning_target_summary_leads_the_page` (agreed outcome, then counts of capabilities and of deduplicated skill labels, before the sections); `test_sections_appear_in_order` (to practice, needs clarification, already covered, out of scope; a section with no items is omitted); `test_needs_clarification_keeps_answer_and_skip_controls`; `test_out_of_scope_keeps_restore_and_essential_warning`; `test_covered_section_shows_evidence`. Keep the D21 fallback-link tests unchanged.
- [ ] **Step 2: Run** `php artisan test --filter=GapPageTest` and expect the new tests to fail.
- [ ] **Step 3: Implement** the four sections with the ids above, primary to-practice section expanded, covered and out-of-scope compact, every existing form (known, exclude, restore, clarify, narrow, add target, **Build my path**) and warning unchanged in fields and actions; the D21 notice keeps its real `route('goals.outcome', $goal)` link and stays hidden once the goal is under way.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(gap): target-first gap page with four clear states" -m "Decision: D1" -m "Decision: D4"`

### Task 4: V2-4d: Profile, goal, review and proposal page polish

**Files:**
- Modify: `resources/views/profile/import.blade.php`, `resources/views/profile/draft.blade.php`, `resources/views/profile/show.blade.php`
- Modify: `resources/views/goals/outcome.blade.php`, `resources/views/goals/edit.blade.php`
- Modify: `resources/views/review/index.blade.php`, `resources/views/proposals/index.blade.php`, `resources/views/proposals/_form.blade.php`
- Test: `tests/Feature/Profile/CvImportFlowTest.php`, `tests/Feature/Profile/ProfileEditTest.php`, `tests/Feature/Review/ReviewQueueTest.php`

**Interfaces:**
- Consumes: `V2 CSS tokens` (with the V1 `<x-card>`, `<x-badge>`, `<x-alert>` components SHELL upgrades)
- Produces: `polished profile goal review pages` (no new names)

- [ ] **Step 1: Write the failing tests**: `ProfileEditTest::test_profile_summary_is_a_short_secondary_note` (the experience summary renders inside `.profile-summary` after the skills list heading); `CvImportFlowTest::test_import_page_offers_three_sources_with_labels` (PDF upload, paste, built-in sample, each with a visible `<label>`); `ReviewQueueTest::test_review_actions_are_labelled_buttons` (approve, match, decline remain `<button>` elements with their current text).
- [ ] **Step 2: Run** `php artisan test --filter='ProfileEditTest|CvImportFlowTest|ReviewQueueTest'` and expect the new tests to fail.
- [ ] **Step 3: Implement** each page with SHELL components and classes: cards for groups, `.table` restyle for lists, form fields with visible labels and help text, badges for levels and statuses. `goals/outcome` keeps every `GoalFlowTest` and `Walkthrough2Test` hook and the `Basic suggestion (LLM unavailable)` label; `goals/edit` keeps `Walkthrough6Test` fields. No behavior, route or field change.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(ui): polish profile, goal, review and proposal pages" -m "Decision: D1" -m "Decision: D2"`
