# GAP: Skill gap Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Read `docs/plans/00-contracts.md` and `docs/decisions.md` (D4, D12) first.

**Goal:** Product spec journey §3. Requirements come from the agreed outcome, each with a reason. The learner's evidence classifies each as carries over, needs practice or uncertain. A clarifying question appears only when its answer changes the first exercise. The three learner edits work, as do full coverage and the essential-skill warning.

**Architecture:** `GapService` (derive, persist and report requirements, keeping learner edits), `GapEditService` (edits), and one gap page that shows the outcome above the editable gap with **Build my path**.

**Tech Stack:** Laravel, Blade.

**Spec:** `docs/product-spec.md` §3, `docs/engineering-spec.md` §3.3.

## Global Constraints

See `docs/plans/00-contracts.md`. "Unknown levels on unrelated skills need no input": no question is asked for a skill that is not a requirement.

## Review Focus

Item 1 (cross-learner requirement ids) and item 4 (double **Build my path**) are tested in Task 3.

---

### Task 1: GapService: derive, classify and persist requirements

**Files:**
- Create: `app/Services/Gap/GapService.php`, `app/Services/Gap/LearnerEvidence.php`
- Test: `tests/Feature/Gap/GapServiceTest.php`

**Interfaces:**
- Consumes: CAP Task 1 (`CapabilityLibrary::matchOutcome`, `CapabilityLibrary::genericFor`, `CapabilityLibrary::customFor`), BASE Task 4 (`SkillMatcher::findByName`, `SkillGraphService`, `LearnerSeeder`), BASE Task 3 (`Goal`, `GoalRequirement`, `LearnerSkill`), BASE Task 2 (`GapReport`, `GapItem`, `GapStatus`, `RequirementSource`)
- Produces: `GapService::recalculate`, `GapService::report`, `LearnerEvidence::hasBuiltEndpoints`

- [ ] **Step 1: Write the failing tests** (seeded catalog and learners):
  - `test_builder_carries_over_http_basics_with_evidence`: with the outcome "Build a Laravel API that lists tasks and accepts a new task." for `django-api-builder`, `http:request-basics` is `CarriesOver`, its `skipReason` mentions "Django" and the evidence quotes the learner's note. `laravel:list-endpoint` and `laravel:create-endpoint` are `NeedsPractice`. There is no `sql:task-storage` item.
  - `test_consumer_needs_http_basics`: the same outcome for `api-consumer` gives `http:request-basics` `NeedsPractice`.
  - `test_unclear_http_experience_asks_question`: a learner with REST API at `Unknown` and no evidence gets `http:request-basics` `Uncertain` with `clarificationQuestion` exactly "Have you implemented an endpoint yourself?".
  - `test_unrelated_unknown_levels_get_no_question`: Docker at `Unknown` produces no item and no question.
  - `test_sql_requirement_reason_when_storing`: with "…stores tasks in a relational database", the `sql:task-storage` reason is the contract sentence, and a learner with SQL `WorkIndependently` has it `CarriesOver`.
  - `test_recalculate_keeps_learner_edits`: an `Excluded` requirement stays excluded. A clarification answer survives. A requirement with source `Added` stays.
  - `test_target_requirements_from_goal_creation_are_kept`: GOAL's source `Target` rows get a generic capability when the outcome does not cover their skill.
  - `test_custom_pending_target_has_no_relationships`: a requirement with `skill_proposal_id`, `custom_skill_name` "Htmx" and no `skill_id` gives `hasCatalogRelationships` false. It is `NeedsPractice` and essential.
  - `test_fully_covered_outcome`: a learner with Laravel, PHP and REST API at `WorkIndependently` and endpoint evidence gets `fullyCovered` true. `coverageEvidence` names the supporting skills and notes.
  - `test_report_reads_without_writing`.
- [ ] **Step 2: Run** `php artisan test --filter=GapServiceTest` and expect it to fail.
- [ ] **Step 3: Implement** the classification rules:
  1. Requirements are `matchOutcome(agreed_outcome)`, plus the goal's existing `Target`/`Added` rows (a generic capability when no matched capability covers that skill), plus custom pending targets (`customFor`). Each capability's catalog skill names resolve to ids through `SkillMatcher::findByName`. The first resolvable name is the requirement's skill, else `customSkillName`.
  2. `LearnerEvidence::hasBuiltEndpoints(Learner)` is true when a Known skill among REST API, API, Django, Flask, FastAPI, Express.js, Nest.js, Spring Boot or Laravel is at `WorkIndependently` or above, or has evidence matching `/\b(built|implemented|developed|designed|maintained)\b/i`.
  3. `http:request-basics`: built endpoints gives `CarriesOver` (skipReason names the skill and evidence). Only consumed or `FollowExample` gives `NeedsPractice`. A REST API or API skill at `Unknown` with no evidence gives `Uncertain` plus the question. No API skill at all gives `NeedsPractice`. A stored clarification answer "yes" gives `CarriesOver`, "no" gives `NeedsPractice`, and "skipped" keeps `Uncertain`.
  4. Any other requirement whose skill the learner knows at a level that `meets` the required level is `CarriesOver`, with the evidence. Otherwise it is `NeedsPractice`.
  5. `fullyCovered` means every non-excluded item is `CarriesOver`.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(gap): derive and classify requirements from outcome and evidence" -m "Decision: D4"`

### Task 2: GapEditService: learner edits on the gap

**Files:**
- Create: `app/Services/Gap/GapEditService.php`, `app/Services/Gap/ExclusionResult.php`
- Test: `tests/Feature/Gap/GapEditServiceTest.php`

**Interfaces:**
- Consumes: GAP Task 1 (`GapService::recalculate`, `GapService::report`), PROFILE Task 1 (`ProfileService::setSkill`)
- Produces: `GapEditService::markKnown`, `GapEditService::exclude`, `GapEditService::restore`, `GapEditService::addTarget`, `GapEditService::answerClarification`, `GapEditService::skipClarification`, `GapEditService::narrowOutcome`, `ExclusionResult(GapReport $report, bool $wasEssential, ?string $affectedOutcomePart)`

- [ ] **Step 1: Write the failing tests**:
  - `test_i_already_know_php_updates_profile_and_gap`: `markKnown($goal, PHP, WorkIndependently)` sets the learner's PHP learner skill to `WorkIndependently` and the returned report reflects it.
  - `test_exclude_goal_only_requirement_keeps_profile`: excluding `sql:task-storage` makes it `Excluded`. The learner's SQL skill is unchanged and `wasEssential` is false.
  - `test_exclude_essential_warns_with_affected_part`: excluding `laravel:list-endpoint` gives `wasEssential` true and `affectedOutcomePart` "lists tasks". The item is still `Excluded`, so the learner can narrow the outcome or restore the skill.
  - `test_restore_and_narrow`: `restore` brings the item back. `narrowOutcome($goal, 'Build a Laravel API that accepts a new task.')` updates the outcome and recalculates.
  - `test_also_learn_automated_testing_adds_target`: `addTarget($goal, Automation Testing)` adds an item with source `Added`, key `testing:feature-tests`, `NeedsPractice`.
  - `test_clarification_answer_and_skip`: "yes" gives `CarriesOver`, "no" gives `NeedsPractice`, and skip keeps `Uncertain` with `clarification_answer` "skipped".
- [ ] **Step 2: Run** `php artisan test --filter=GapEditServiceTest` and expect it to fail.
- [ ] **Step 3: Implement** each edit as a persisted change followed by `GapService::recalculate`. `affectedOutcomePart` is the first capability keyword found in the agreed outcome.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(gap): learner edits: known skill, scope exclusion, added target, clarification" -m "Decision: D4"`

### Task 3: Gap page with Build my path, plus walkthroughs 2 and 4

**Files:**
- Create: `routes/web/gap.php`
- Create: `app/Http/Controllers/GapController.php`, `app/Http/Requests/MarkKnownRequest.php`, `app/Http/Requests/AddTargetRequest.php`, `app/Http/Requests/ClarifyRequest.php`, `app/Http/Requests/NarrowOutcomeRequest.php`
- Create: `resources/views/gap/show.blade.php`
- Test: `tests/Feature/Gap/GapPageTest.php`, `tests/Feature/Acceptance/Walkthrough2Test.php`, `tests/Feature/Acceptance/Walkthrough4Test.php`

**Interfaces:**
- Consumes: GAP Task 2 (`GapEditService`), GAP Task 1 (`GapService`), GOAL Task 2 (`PUT /goals/{goal}/outcome`), PATH Task 2 (`GET /goals/{goal}/path`), PATH Task 1 (`PathGenerationService::generate`), BASE Task 5 (`layouts.app`, `CurrentLearner`)
- Produces: `GapController`, `GET /goals/{goal}/gap`, `POST /goals/{goal}/path`, `POST /goals/{goal}/gap/known`, `POST /goals/{goal}/gap/targets`, `POST /goals/{goal}/gap/narrow`, `POST /goals/{goal}/gap/requirements/{requirement}/exclude`, `POST /goals/{goal}/gap/requirements/{requirement}/restore`, `POST /goals/{goal}/gap/requirements/{requirement}/clarify`

- [ ] **Step 1: Write the failing tests**:
  - `GapPageTest`:
    - `test_outcome_shown_above_gap`: the outcome text appears before the first requirement in the HTML. Each requirement shows its skill, expected performance, reason and status badge ("Carries over", "Needs practice" or "Uncertain"). A carried item shows its evidence with a "Not right? Correct it" control (markKnown or clarify).
    - `test_clarifying_question_with_skip`: the question text, Yes/No and "Skip: start with an optional introductory exercise".
    - `test_essential_exclusion_shows_warning_with_choices`: "Narrow the outcome" and "Restore".
    - `test_full_coverage_shows_evidence_and_refine_offer`: the text "Your profile already covers this outcome" plus the evidence and a "Refine the goal" link to `goals.outcome`.
    - `test_custom_target_shows_no_relationships_notice`: "This skill has no catalog relationships yet. Exercises are based on your stated outcome."
    - `test_build_my_path_activates_goal_and_redirects`: the goal becomes `Active`, one path exists, and the redirect goes to `path.show`.
    - `test_build_my_path_twice_creates_one_path`.
    - `test_other_learners_goal_and_requirement_are_404`.
  - `Walkthrough2Test` (product walkthrough 2): select Laravel, edit the proposed outcome and reach the gap. Separately, describe "Build a Laravel API that lists tasks" and land directly on `gap.show` with the outcome above the gap. Re-request `profile.show`, `goals.outcome` and `gap.show` in a fresh session after switching back to the learner: the profile, the original goal and the agreed outcome are all shown.
  - `Walkthrough4Test` (product walkthrough 4): "I already know PHP" updates the profile at the confirmed level. Excluding a goal-only requirement changes the gap but not the profile. After **Build my path**, no step has the excluded outcome key and no step practices PHP. The essential warning is shown when excluding `laravel:list-endpoint`. A fully covered outcome names its supporting experience.
- [ ] **Step 2: Run** `php artisan test --filter='GapPageTest|Walkthrough2Test|Walkthrough4Test'` and expect it to fail.
- [ ] **Step 3: Implement** the routes, controller and view. `gap.show` calls `GapService::recalculate` on GET only when the goal is still `Draft`, otherwise `report`. `path.build` runs `recalculate`, then `PathGenerationService::generate`, sets the goal to `Active` and redirects to `path.show`. **Build my path** is the page's primary button, under the outcome and the gap.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(gap): gap page with edits and Build my path; walkthroughs 2 and 4" -m "Decision: D4"`
