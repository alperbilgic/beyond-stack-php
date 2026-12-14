# BUDGET: Daily time budget extension Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Read `docs/plans/00-contracts.md` and `docs/decisions.md` (D7, D11) first.

**Goal:** Product spec's first extension. A learner with 20 minutes a day gets a shorter focus that advances the same goal. A missed day leaves the next exercise ready, with no reset and no penalty.

**Architecture:** `learners.daily_budget_minutes` already exists. This adds `learners.last_active_on` and a `DailyBudgetService` that splits a step into budget-sized parts **at display time**, so path data and credit stay untouched. There is one settings form and the path page shows the focus.

**Tech Stack:** Laravel, Blade, Carbon.

**Spec:** `docs/product-spec.md` § Product choices (daily time budget), `docs/engineering-spec.md` §3.6.

## Global Constraints

See `docs/plans/00-contracts.md`.

## Review Focus

Budgets of 0, negative or above 480 minutes are rejected. A step shorter than the budget is never split.

---

### Task 1: Daily budget, bite-sized focus and missed-day continuity

**Files:**
- Create: `database/migrations/2026_12_20_000100_add_last_active_on_to_learners_table.php`
- Create: `app/Services/Budget/DailyBudgetService.php`, `app/Services/Budget/DailyFocus.php`
- Create: `routes/web/budget.php`, `app/Http/Controllers/BudgetController.php`, `app/Http/Requests/UpdateBudgetRequest.php`
- Create: `resources/views/budget/_focus.blade.php`, `resources/views/budget/_form.blade.php`
- Modify: `resources/views/path/show.blade.php`
- Modify: `app/Models/Learner.php`
- Test: `tests/Feature/Budget/DailyBudgetTest.php`

**Interfaces:**
- Consumes: ACCEPT Task 1 (core walkthroughs green, worklog `D7`), PATH Task 4 (`GET /goals/{goal}/revision`), PATH Task 2 (`ProgressService::summary`, `path/show.blade.php`)
- Produces: `DailyBudgetService::focusFor(Learner $l, LearningPath $p, CarbonImmutable $today): DailyFocus`, `DailyFocus(?int $stepId, int $part, int $parts, int $minutes, bool $returningAfterGap, int $daysAway)`, `PUT /settings/budget`

- [ ] **Step 1: Write the failing tests**:
  - `test_no_budget_shows_full_step`: `parts` 1 and minutes equal to the step's.
  - `test_twenty_minute_budget_splits_long_step`: a 45-minute next step gives `parts` 3, part 1, minutes 20. The page shows "Today's 20-minute focus: part 1 of 3" with the same outcome and criterion.
  - `test_short_step_not_split`: 15 minutes with a 20 budget gives `parts` 1.
  - `test_missed_day_keeps_next_exercise_ready`: `last_active_on` 3 days ago gives `returningAfterGap` true and `daysAway` 3. The page shows "Welcome back: your next exercise is ready" and the completed steps and next step are unchanged. There is no streak and no reset.
  - `test_budget_update_validates_range`: 20 is accepted, 0 and 481 are rejected, empty clears it.
  - `test_completing_a_step_updates_last_active_on`. Record activity in `DailyBudgetService::touch(Learner $l, CarbonImmutable $today)`, called from the path page view and the budget controller. `ProgressService` stays untouched.
- [ ] **Step 2: Run** `php artisan test --filter=DailyBudgetTest` and expect it to fail.
- [ ] **Step 3: Implement**. `parts = ceil(minutes / budget)` and the current part is 1. A part is a focus within the same step and completes nothing on its own. Include `budget/_focus` above the next step in `path/show.blade.php` and `budget/_form` in its sidebar. Add `last_active_on` to the `Learner` fillable list and casts.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(budget): daily time budget focus and missed-day continuity" -m "Decision: D7"`
