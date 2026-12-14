# PICK: Pre-selected profile skills and searchable goal picker Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Read `docs/v2-ux-spec.md` §4, `docs/plans/00-contracts.md` and `docs/decisions.md` (D2, D22) first.

**Goal:** Spec V2 feature 3. `/goals/new` opens with the learner's saved catalog skills already checked and badged `From profile`, with instant search and filters over the 100-skill catalog, and unchecking a box never touches the profile.

**Architecture:** `GoalController::create()` passes the current learner's saved catalog skill ids by intent. The view decides between profile defaults and `old()` input with a hidden `goal_form=catalog` marker on the catalog form only. Search and filters are page-local vanilla JS that toggles the `hidden` attribute, so every checkbox stays in the form; without JS the page is the full checkbox list.

**Tech Stack:** Laravel controller and Blade, page-local `@push('styles')` CSS using the V1 `--color-*` aliases, inline vanilla JS.

**Spec:** `docs/v2-ux-spec.md` §4.

## Global Constraints

See `docs/plans/00-contracts.md`. This task runs beside SHELL (V2-1): style only with the V1 aliases (`--color-*`, `--radius`, `--space`) and V1 classes, which SHELL keeps.

## Review Focus

1. `known_skill_ids[]=abc`, `known_skill_ids=5` (not an array), ids not in the catalog and duplicate ids on a failed catalog submit do not 500 and do not check unrelated rows.
2. Clearing every box in one group and failing validation keeps that group empty instead of snapping back to the profile.
3. A failed description submit keeps the profile defaults on the catalog form.
4. Switching learners shows the new learner's defaults, never the previous learner's.
5. A filter that hides checked rows still submits them.

---

### Task 1: V2-3: Pre-selected known/target skills and searchable goal picker

**Files:**
- Modify: `app/Http/Controllers/GoalController.php` (`create()` and a private helper only)
- Modify: `resources/views/goals/create.blade.php`
- Test: `tests/Feature/Goals/GoalFlowTest.php`

**Interfaces:**
- Consumes: `LearnerSkill` (`skill_id`, `intent`), `CurrentLearner::require()`, routes `goals.store-skills`, `goals.store-description`, `profile.show`
- Produces: `goals.create view data profileKnownSkillIds profileTargetSkillIds` (`list<int>` each, plus `profileSkillIds` for the badge); catalog form marker `<input type="hidden" name="goal_form" value="catalog">`

- [ ] **Step 1: Write the failing tests** in `GoalFlowTest`:
  - `test_profile_known_and_target_skills_are_prechecked` (after `profile.draft.confirm` or `profile.skills.store`, `GET goals.create` has the known skill's `known_skill_ids[]` box and the target skill's `target_skill_ids[]` box `checked`, and both rows show "From profile").
  - `test_custom_profile_skills_are_ignored` (a `LearnerSkill` with `skill_id` null checks nothing).
  - `test_cleared_target_group_stays_cleared_after_failed_catalog_submit` (post `goal_form=catalog` with no `target_skill_ids`, which fails `required`; the follow-up page has no `target_skill_ids[]` box checked and keeps the submitted known boxes).
  - `test_cleared_known_group_stays_cleared_after_failed_catalog_submit` (post `goal_form=catalog`, no `known_skill_ids`, and `target_skill_ids` = `['999999']`, which fails the catalog rule; no `known_skill_ids[]` box is checked).
  - `test_malformed_ids_on_failed_catalog_submit_are_ignored` (`known_skill_ids` = `['abc', '999999', '3', '3']`: only skill 3 is checked, status 200).
  - `test_failed_description_submit_keeps_profile_defaults`.
  - `test_switching_learner_updates_defaults`.
  - `test_skill_can_be_marked_known_and_to_learn` (both boxes checked for one profile skill; submitting creates the goal as today).
  - `test_unchecking_never_changes_the_profile` (submit with a profile skill unchecked; its `LearnerSkill` row, level and evidence are unchanged).
  - `test_picker_has_filters_and_profile_link` (page contains `Filter skills by name...`, buttons `All`, `From profile`, `To learn` as `type="button"`, the empty-results message, a link to `route('profile.show')`, and the `goal_form` marker inside the catalog form only).
- [ ] **Step 2: Run** `php artisan test --filter=GoalFlowTest` and expect the new tests to fail.
- [ ] **Step 3: Implement `create()`**: query the current learner's `LearnerSkill` rows with `skill_id !== null`, split by `SkillIntent`, pass `profileKnownSkillIds`, `profileTargetSkillIds` and `profileSkillIds` with `skills`.
- [ ] **Step 4: Implement the view.** When `old('goal_form') === 'catalog'`, restore each group from `old()` on its own: keep array entries that are digit strings or ints, cast to int, intersect with catalog ids; a missing group is `[]`. Otherwise use the profile ids. Each row: name, `From profile` badge when in `profileSkillIds`, `Already known` and `To learn` checkboxes with visible labels. Header line `N known selected · M to learn` (server-rendered from the checked state, updated by JS). Helper line: "Unchecking a skill only affects this goal. Edit your saved skills in your profile." with the profile link. JS in an inline `<script>` at the end of the page's content section (the layout has no scripts stack and belongs to SHELL): filter by name (case-insensitive substring), `From profile` shows badged rows, `To learn` shows rows whose `To learn` box is checked, sets `hidden` on non-matching rows, shows "No skills match your filter." when none match, updates the counts on change. Buttons carry `aria-pressed`.
- [ ] **Step 5: Run** `composer check` and expect it green.
- [ ] **Step 6: Commit**: `git commit -m "feat(goals): pre-select profile skills and filter the catalog picker" -m "Decision: D2"`
