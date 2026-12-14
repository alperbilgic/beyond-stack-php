# SHELL: V2 design system, layout shell and shared components Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Read `docs/v2-ux-spec.md` §5, `docs/plans/00-contracts.md` (§ UI kit and § V2 contracts) and `docs/decisions.md` (D17, D22, D23) first.

**Goal:** Spec V2 feature 4 foundation. Give every page one zero-build, light editorial design system: tokens, header, a 4-step journey bar and upgraded shared components, while every V1 page keeps working unchanged.

**Architecture:** `public/css/app.css` is rewritten around the spec's tokens and keeps every V1 class and custom-property alias, so pages restyled later (PAGES) and pages left alone both render. The journey bar is a class-based Blade component (`App\View\Components\JourneyBar`, auto-discovered, no provider change) that reads the current learner and the goal being viewed. The layout keeps its contract: `@yield('title')`, `@yield('content')`, `@stack('styles')`, flash `status`, validation errors.

**Tech Stack:** Laravel 13 Blade (anonymous and class components), plain CSS, no JS build.

**Spec:** `docs/v2-ux-spec.md` §1 (non-regression), §5.

## Global Constraints

See `docs/plans/00-contracts.md`. Zero new composer or npm dependencies. System font stacks only (no CDN). Every flow works with JavaScript disabled.

## Review Focus

1. A learner with no skills, no goal or no path still gets a journey bar with no broken links and no 500.
2. A goal id in the URL that belongs to another learner never feeds the journey bar (it falls back to the current goal).
3. The header wraps at 360px without horizontal scroll; keyboard focus is visible on every control.
4. `LearnerSwitchTest` asserts the dashboard does not contain "Import a CV" once the learner has a profile: the journey bar and nav must not print that text.
5. Existing `@push('styles')` blocks that use `--color-*` aliases keep their look.

---

### Task 1: V2-1: Design system, layout shell, journey bar and shared components

**Files:**
- Modify: `public/css/app.css`
- Modify: `resources/views/layouts/app.blade.php`
- Modify: `resources/views/components/card.blade.php`, `resources/views/components/badge.blade.php`, `resources/views/components/alert.blade.php`
- Create: `resources/views/components/progress-bar.blade.php`
- Create: `app/View/Components/JourneyBar.php`, `resources/views/components/journey-bar.blade.php`
- Test: `tests/Feature/Shell/LlmOutageToggleTest.php`
- Test: `tests/Feature/Shell/JourneyBarTest.php`

**Interfaces:**
- Consumes: V1 layout, `CurrentLearner::get()`, `Learner::currentGoal()`, `Goal::activePath()`
- Produces: `ProgressBarComponent`: `<x-progress-bar :completed="int" :total="int" :remaining-minutes="int" label="?string">`
- Produces: `JourneyBarComponent`: `<x-journey-bar>` (`App\View\Components\JourneyBar`), rendered by the layout
- Produces: `V2 CSS tokens` (`--bg-canvas`, `--bg-surface`, `--bg-subtle`, `--border`, `--border-strong`, `--ink-primary`, `--ink-secondary`, `--ink-muted`, `--shadow-sm`, `--shadow-md`, `--radius-sm`, `--radius-md`, `--radius-lg`, `--radius-pill`) and the V2 utility classes listed in contracts § V2 contracts

- [ ] **Step 1: Write the failing tests** in `tests/Feature/Shell/JourneyBarTest.php` (RefreshDatabase, seed `SkillCatalogSeeder`):
  - `test_no_journey_bar_without_a_learner`: `GET /learners` with no learner selected has no `nav.journey-bar`.
  - `test_new_learner_is_on_profile_stage`: a learner with no skills on `/` sees the four labels in order `1. Profile`, `2. Goal`, `3. Skill Gap`, `4. Learning Path` and exactly one `aria-current="step"`, on Profile.
  - `test_stage_follows_the_viewed_page`: with a goal and an active path, `gap.show` marks `3. Skill Gap` current, `path.show` marks `4. Learning Path` current, `goals.create` marks `2. Goal` current, `profile.show` marks `1. Profile` current; reached stages carry the `is-done` class.
  - `test_viewed_goal_wins_over_current_goal`: a learner with two goals, viewing the older goal's gap page, gets links to that goal's gap and path.
  - `test_other_learners_goal_id_is_ignored`: on `GET /goals/{otherLearnersGoal}/gap` (a 404 page) the bar shows nothing from that goal; on a page of the current learner it uses `currentGoal()`.
  - In `LlmOutageToggleTest`, add `test_llm_status_pill_and_toggle_keep_their_copy`: the header still shows "LLM: off" / "LLM: on" / "LLM: simulated outage", "Simulate outage", "End simulated outage", "Set by configuration" in the same cases as today.
- [ ] **Step 2: Run** `php artisan test --filter='JourneyBarTest|LlmOutageToggleTest'` and expect the new tests to fail.
- [ ] **Step 3: Implement** `App\View\Components\JourneyBar` (`public function __construct(CurrentLearner $currentLearner)`, `render(): View`). Stage rules: Profile is done when the learner has at least one `LearnerSkill`; Goal is done when the viewed goal exists; Skill Gap is done when the goal has a stored requirement or a path; Learning Path is done when the goal has an active or completed path. The viewed goal is `request()->route('goal')` resolved with `$learner->goals()->find((int) ...)`, else `$learner->currentGoal()`. The current stage comes from the route name: `profile.*` → Profile, `goals.create|goals.store-*|goals.outcome*|goals.edit|goals.update` → Goal, `gap.*` → Skill Gap, `path.*|steps.*|revision.*` → Learning Path, otherwise the first stage not yet done (none when all are done). Links: Profile → `profile.show`, Goal → `goals.outcome` when a goal exists, else `goals.create`, Skill Gap → `gap.show`, Learning Path → `path.show`; a stage with no target renders as text, not a link.
- [ ] **Step 4: Implement the CSS and components.** Tokens exactly as spec §5 (canvas `#f8fafc`, surface `#ffffff`, subtle `#f1f5f9`, border `#e2e8f0`, strong `#cbd5e1`, ink `#0f172a` / `#334155` / `#64748b`, primary `#4f46e5` / hover `#4338ca` / tint `#eef2ff` / border `#c7d2fe`, success text `#047857` on `#ecfdf5` border `#a7f3d0`, warning `#92400e` / `#fffbeb` / `#fde68a`, danger `#be123c` / `#fff1f2` / `#fecdd3`, info `#1d4ed8` / `#eff6ff` / `#bfdbfe`, radii 6/10/14/9999px). Keep every V1 class from contracts § UI kit and map `--color-text`, `--color-muted`, `--color-bg`, `--color-surface`, `--color-border`, `--color-primary`, `--radius`, `--space` onto the new tokens. System sans and mono stacks from the spec, `letter-spacing: -0.02em` on headings, `font-variant-numeric: tabular-nums` on `.num`, visible `:focus-visible` rings. `card`, `badge`, `alert` keep their props (`title`, `tone`, `type`) and `$attributes` merging; badge adds tones `primary` and `danger`, alert adds `success`. `progress-bar` renders a `<div role="progressbar" aria-valuemin="0" aria-valuemax="{{ $total }}" aria-valuenow="{{ $completed }}">` with "N of M done" and "X min left" text (`label` overrides the first line); total 0 renders a 0% bar without dividing by zero. The header wraps at 360px: brand, nav, learner pill with Switch, Review link, LLM pill with the outage toggle form unchanged.
- [ ] **Step 5: Run** `composer check` and expect it green (every existing test included).
- [ ] **Step 6: Commit**: `git commit -m "feat(ui): V2 design system, journey bar and shared components" -m "Decision: D1"`
