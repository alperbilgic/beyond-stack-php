# ACCEPT: Cross-flow acceptance walkthroughs Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Read `docs/plans/00-contracts.md` and `docs/decisions.md` (D9, D10) first.

**Goal:** Walkthroughs 1 and 5 run end to end over HTTP across PROFILE, GOAL, GAP and PATH. This task also writes the D7 worklog entry one step ahead of the budget code (D9).

**Architecture:** Feature tests only, plus one worklog entry. When a walkthrough fails because of a defect in app code, report it to the orchestrator: this task's write set is tests and the worklog.

**Tech Stack:** PHPUnit feature tests.

**Spec:** `docs/product-spec.md` § Acceptance walkthrough 1 and 5, `docs/engineering-spec.md` §5.

## Global Constraints

See `docs/plans/00-contracts.md`.

## Review Focus

These tests drive the real HTTP routes, never services directly, so they catch wiring gaps between plans.

---

### Task 1: Walkthroughs 1 and 5, and the D7 worklog entry

**Files:**
- Create: `tests/Feature/Acceptance/Walkthrough1Test.php`, `tests/Feature/Acceptance/Walkthrough5Test.php`
- Modify: `.worklog/README.md`

**Interfaces:**
- Consumes: PROFILE Task 2 (`POST /profile/import`), GOAL Task 2 (`POST /goals/describe`), GAP Task 3 (`POST /goals/{goal}/path`), PATH Task 2 (`GET /goals/{goal}/path`)
- Produces: worklog entry `D7`

- [ ] **Step 1: Write the tests**:
  - `Walkthrough1Test`: create a blank learner and paste a fictional CV mentioning Django, REST APIs and SQL. Correct one match on the draft and continue without rating SQL. Describe the goal "Build an in-memory Laravel endpoint that lists tasks" and press **Build my path**. The path page shows a first exercise. The learner's SQL level is still `unknown`. No database column contains the CV sentinel text, and `session('cv_draft')` is null.
  - `Walkthrough5Test`: switch to `django-api-builder` and set the outcome "Build a Laravel API that lists tasks and accepts a new task." Build the path. Do the same for `api-consumer`. The two first steps differ. The builder's first step is "Port a list endpoint you have written before" and has no `http:request-basics` step. The consumer's first step is the intro exercise. Each path page shows a "Why this step" reason that names that learner's own experience (Django, or consuming APIs from the frontend).
- [ ] **Step 2: Run** `php artisan test --filter='Walkthrough1Test|Walkthrough5Test'` and expect it green. A failure is an integration defect: record the failing assertion and the file at fault in your report.
- [ ] **Step 3: Worklog** (D9): add `### D7. ...` (daily time budget and missed-day continuity, engineering spec §3.6, decision D11), 12–16 lines in the D1 layout, with the file under 200 lines.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "test(acceptance): walkthroughs 1 and 5 end to end; worklog D7" -m "Decision: D2" -m "Decision: D4"`
