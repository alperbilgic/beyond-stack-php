# V2ACC: V2 acceptance suite, worklog wrap-up and submission audit Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Read `docs/v2-ux-spec.md` §1 and §7, `docs/plans/00-contracts.md` and `docs/decisions.md` (D9, D19, D22, D23) first.

**Goal:** Spec V2 §7. One acceptance test file proves the four V2 features end to end, the worklog closes V2 under 200 lines, and the submission gates pass.

**Architecture:** A feature test per checklist item in one file, using the real catalog (`SkillCatalogSeeder`) and `FakeLlmClient` / `Http::fake()` for LLM calls. No product code changes; a gap the suite finds is reported, not fixed here.

**Tech Stack:** PHPUnit feature tests, shell scripts already in `scripts/`.

**Spec:** `docs/v2-ux-spec.md` §7.

## Global Constraints

See `docs/plans/00-contracts.md`. This task is the only V2 writer of `.worklog/README.md` (D9). Commit trailers name only D1–D7.

## Review Focus

1. Both LLM modes (fake personalized and basic fallback) produce 3–5 instructions on every new step.
2. A legacy step row (instructions null) renders cleanly next to new steps.
3. A revision keeps completed credit and the completed step's stored instructions.
4. CV import then `/goals/new` shows the profile skills pre-checked; unchecking never changes the profile.
5. No page of the app contains an external font or CDN URL.

---

### Task 1: V2-5: V2 acceptance suite, worklog wrap-up and submission audit

**Files:**
- Create: `tests/Feature/Acceptance/V2UxAcceptanceTest.php`
- Modify: `.worklog/README.md`

**Interfaces:**
- Consumes: `NextExerciseHooks`, `home view data progressSummary targetSkillLabels topKnownSkillLabels`, `gap page sections`, `goals.create view data profileKnownSkillIds profileTargetSkillIds`, `JourneyBarComponent`, `LearningStep::instructionList(): list<string>`, `polished profile goal review pages`
- Produces: `V2 acceptance suite`

- [ ] **Step 1: Write the tests** in `V2UxAcceptanceTest` (RefreshDatabase, seed `SkillCatalogSeeder`, D19): `test_guided_steps_in_basic_mode`, `test_guided_steps_in_personalized_mode` (FakeLlmClient with 3–5 instructions), `test_invalid_llm_instructions_fall_back_to_basic_path` (`Http::fake()` with 6 instructions), `test_legacy_step_renders_without_invented_actions`, `test_revision_carries_instructions_and_keeps_credit`, `test_target_first_dashboard_and_path`, `test_gap_page_keeps_all_four_states`, `test_cv_import_prechecks_profile_skills_on_goal_picker`, `test_unchecking_on_picker_never_mutates_profile`, `test_journey_bar_marks_current_stage`, `test_no_external_font_or_cdn_urls` (every page of the walkthrough has no `fonts.googleapis`, `cdn.`, `unpkg`, `jsdelivr` reference and `public/css/app.css` has no `@import url(`).
- [ ] **Step 2: Run** `php artisan test --filter=V2UxAcceptanceTest`. Expect PASS; a failure is a product gap: stop and report it (`fr ask`) instead of changing product code.
- [ ] **Step 3: Update the worklog**: refresh the `Looking back` lines of the D1, D2, D4, D5 and D6 entries with what V2 taught, keep the build table accurate, and keep the file under 200 lines (`wc -l .worklog/README.md`).
- [ ] **Step 4: Run the gates**: `composer check`, `./scripts/check-submission.sh`, and the trailer audit `git log --format='%H%n%B' <fleet baseline>..HEAD | grep -E '^Decision: ' | grep -vE '^Decision: D[1-7]$'` (expect no output), plus `git diff <fleet baseline>..HEAD | grep -nE '@[a-z0-9.-]+\.[a-z]{2,}|/home/|/[U]sers/|sk-[A-Za-z0-9]'` (expect no secret, email or local path; fictional fixture addresses only if they already existed). Report the results in the task summary.
- [ ] **Step 5: Commit**: `git commit -m "test(acceptance): V2 UX acceptance suite and worklog wrap-up" -m "Decision: D1" -m "Decision: D6"`
