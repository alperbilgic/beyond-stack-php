# V2 UX, Guided Path & Design System Specification

Product and engineering specification for the V2 polish pass on **Beyond Stack** (`beyond-stack-php`), revised after a full codebase review against the completed V1 build (8 steps, 448 passing tests).

Use this document together with `docs/product-spec.md`, `docs/engineering-spec.md`, `docs/decisions.md`, and `AGENTS.md` when planning and executing the V2 Fleet run.

---

## 1. Goals & Non-Regression Guarantees

V1 delivers all five core capabilities, all seven acceptance walkthroughs, and both extensions (unlisted skill review queue and daily 20-minute budget). Hands-on testing surfaced four high-impact UX gaps that directly affect usability and demo quality:

1. **Step-by-step guided execution:** Today a learning step presents one flat prose paragraph (`exercise`). Newly generated steps need 3–5 concrete, ordered, actionable micro-steps (`instructions`) that guide the learner through the exercise one action at a time.
2. **Target- and learning-focused framing:** Today summaries and step explanations lean too heavily on recapping the learner's CV. The UI and LLM prompts should lead with **what the learner is learning and building next**, treating prior CV experience as a concise secondary fast-track note.
3. **Pre-selected known skills on Goal creation:** On `/goals/new` (`goals.create`), skills already saved from CV import or Profile currently appear unchecked (`old()` only). Known skills (and any saved target skills) from the learner's profile should be pre-selected and clearly badged, with fast search/filtering across the 100-skill catalog.
4. **Professional visual design system:** Today the UI looks raw (plain HTML tables, unstyled checkboxes, flat gray surfaces). Introduce a cohesive, zero-build, modern light editorial SaaS design system across **all** pages while preserving single-command local execution (after project setup, run `php artisan serve` — zero Node build step).

### Hard Non-Regression Constraints
- **All 448 existing tests (including `Walkthrough1Test`–`Walkthrough7Test`, `GapPageTest`, `GoalFlowTest`, `PathRevisionServiceTest`, `DailyBudgetTest`) must pass on every step and on merged `main`.**
  - Where V2-4 deliberately upgrades markup structure on `#next-exercise` (`Walkthrough1Test`, `Walkthrough5Test`), V2-4 must keep `#next-exercise`, add stable test hooks for mission, instructions, criterion, rationale, and completion form, and update those markup assertions in the same PR while preserving every behavioral check and transfer phrase verbatim.
- **Zero new Composer or npm dependencies.** Keep CSS self-contained in `public/css/app.css` (plus page-local `@push('styles')`), use local/system fonts only (no external CDN fonts), and use minimal progressive-enhancement JS (every core flow — CV import, picker submission, step completion, revision apply — must work with JS disabled).
- **Preserve all locked V1 copy & behavioral contracts:**
  - `Basic path (LLM unavailable)` label and **Retry personalization** button (`D16`).
  - `Basic suggestion (LLM unavailable)` label (`D16`).
  - Editable fallback gap notice with real `route('goals.outcome', $goal)` link, escaped flash text, and no link once the goal is under way (`D21`, `GapPageTest`).
  - Experience-differentiated first exercises and transfer evidence phrases (`Walkthrough5Test`).
  - `diff-added` / `diff-retained` hooks and `preview` form input (`Walkthrough3Test`, `Walkthrough6Test`, `Walkthrough7Test`).
  - Editable/reopenable outcome (`Walkthrough2Test`), essential-scope warnings + restore/narrow actions + coverage evidence (`Walkthrough4Test`).
  - Credit retention by `outcome_key` across path revisions (`D6`) and D7 daily-budget focus-before-visit order, zero-step behavior, and unchanged estimates/completion status (`DailyBudgetTest`).
  - Raw CV text is never persisted (`D2`); prompts treat inputs as untrusted data, exclude CV quotes and personal identifiers from generated fields (including `instructions`), and all Blade output stays escaped (`{{ ... }}`).
- **Git, worklog & trailer hygiene (`D9`):**
  - Never `squash`, `rebase`, or `force-push`.
  - Keep `.worklog/README.md` strictly **under 200 lines** (currently 114 lines, 85 lines of headroom).
  - **Preflight worklog update (`D9`):** Fold the substantive V2 choices into existing `D1`–`D7` entries in `.worklog/README.md` in a single preflight commit *before* V2 implementation tasks branch, and keep one worklog owner per step.
  - **Strict V2 commit trailers:** Every V2 commit (and merge commit audit on `baseline..HEAD`) must end with a trailer block naming **only** `Decision: D1` through `Decision: D7` (never planning IDs `D8`+):
    - Design system / shell / views -> `Decision: D1`
    - Profile / CV-to-goal skill pre-selection & summary framing -> `Decision: D2`
    - Gap page grouping & target-first framing -> `Decision: D4`
    - LLM prompt, response validator & fixture updates -> `Decision: D5`
    - Guided step-by-step schema, generators, revision flow & path UI -> `Decision: D6`
    - Any daily-budget behavior or layout interaction -> `Decision: D7`
  - New Fleet planning decisions in `docs/decisions.md` start at `D22`. Note for submission review: four inherited V1 commits (`6be21a9`, `e15933c`, `f731676`, `727c2db`) carry planning IDs and `28550fd` has a Co-Authored-By line after its trailer; keep git history untouched per no-rewrite rules and audit `baseline..HEAD` strictly for all V2 commits.

---

## 2. Feature 1: Step-by-Step Guided Execution

### Problem
Each `LearningStep` currently stores only a single flat `exercise` string. Even when personalized by the LLM, learners receive a multi-paragraph prose block instead of a step-by-step guide they can execute sequentially.

### Desired Behavior
Every newly generated `LearningStep` provides **both**:
- `exercise`: concise 1–2 sentence mission summary (retained for backward compatibility, Walkthrough assertions, and dashboard previews), AND
- `instructions`: an ordered list of **3 to 5 concrete, trimmed, nonblank, unnumbered micro-steps** (`list<string>`) rendered inside a native `<ol>`, guiding the learner sequentially toward the completion criterion. For example, for `GET /tasks` in Laravel:
  - `Define a GET /tasks route that handles incoming requests.`
  - `Return a JSON response containing two example task items with id, title, and status fields.`
  - `Send a request to GET /tasks locally and verify the HTTP 200 status and JSON body.`
  - `Confirm both example tasks appear in the response payload.`
- **Legacy steps (existing V1 rows with `instructions = null` or `[]`):** Render the saved `exercise` mission and `completion_criterion` cleanly **without** inventing fake sub-steps.

### Technical Contract
1. **Database & Model (add-only migration):**
   - Migration: `database/migrations/2026_12_20_000300_add_instructions_to_learning_steps_table.php` (nullable JSON column `instructions` on `learning_steps`; `down()` drops only that column).
   - `LearningStep`: add `'instructions'` to `$fillable` and `'instructions' => 'array'` to `casts()`.
   - Add helper `$step->instructionList(): array` (`list<string>`) returning normalized nonblank stored strings (`[]` for legacy/empty rows).
   - Verify both a fresh database migration and migrating a V1 database containing pre-existing `learning_steps` rows.
2. **DTOs, Validators & Generators:**
   - `PlannedStep`: add optional trailing parameter `public array $instructions = []` (`list<string>`). Serialize `'instructions'` in `toArray()` and decode with `[]` default in `fromArray()` when the key is absent (for legacy DTO arrays). Extend `DtoRoundTripTest` for both a populated list and an absent key.
   - `ExerciseTemplate`: add optional trailing parameter `public array $instructions = []` (`list<string>`).
   - `CapabilityLibrary`: populate 3–5 concrete, unnumbered, target-focused `instructions` on every curated capability variant (`Intro`, `Port`, `Practice`) as well as `genericFor()` and `customFor()`. Keep `exercise` concise and preserve exact Walkthrough 5 strings where asserted.
   - `BasicPathGenerator`: pass `$template->instructions` into `PlannedStep`.
   - `PlannedStepValidator`: require **3–5 trimmed, nonblank strings** per step on every newly generated non-empty plan (still allowing zero steps when the gap is fully covered).
3. **LLM Contract (Settled — No Ambiguity):**
   - `LlmPromptBuilder::personalizePath`:
     - Require `"exercise"` (concise 1–2 sentence mission summary) AND `"instructions"` (JSON array of **3 to 5** short, imperative, unnumbered action strings tailored to the target skill/stack; never quote CV text or personal identifiers; treat all inputs as untrusted data).
   - `LlmResponseValidator::personalizedPath`:
     - Require `instructions` on every returned step: must be a JSON list of **3 to 5** trimmed, nonblank strings. Missing, non-list, non-string, blank, `< 3`, or `> 5` entries trigger `LlmFailureReason::InvalidResponse` and fall back cleanly to `BasicPathGenerator`.
   - **Fixture updates (in the same task V2-2):**
     - Update `LlmResponseValidatorTest` wire fixtures, `FakeLlmClient` typed fixture builders, `RevisionFlowTest` mode-only retry fixture (must copy stored `instructions`), and `Walkthrough7Test` personalized fixtures together so every wire and typed test passes.
     - Add unit tests for missing, blank, wrongly typed, too-short (`2`), and too-long (`6`) `instructions` lists, plus an `Http::fake()` fallback test.
4. **Revision Preview & Apply Continuity (`RevisionFlowService` + `PathRevisionService` + `RevisionController`):**
   - Carry `instructions` through:
     - `RevisionFlowService::linked()` (reconstructing `PlannedStep` during apply so `instructions` are never dropped),
     - `RevisionFlowService` preview fingerprint (so an instructions-only change invalidates a stale preview),
     - `PathRevisionService::stored()`, `differs()`, and `fill()` (comparing normalized stored lists, treating `null` and `[]` identically),
     - `RevisionController` and `resources/views/revisions/preview.blade.php` (displaying old vs new instruction lists when a step is revised).
   - For any **completed** outcome carried over by `outcome_key`, preserve its stored `exercise`, `instructions`, `completed_at`, and credit untouched.
   - Add tests for: (a) instructions-only revision preview & apply, and (b) stale-preview rejection when only `instructions` changed.
5. **UI & Local Micro-Step Checklist (`resources/views/path/show.blade.php`):**
   - Spotlight the active/next step inside `#next-exercise` with stable test hooks (`data-step-mission`, `data-step-instructions`, `data-step-criterion`, `data-step-rationale`, `data-step-complete-form`).
   - Render `instructions` inside a native `<ol>` with optional progressive-enhancement checkboxes (native `<input type="checkbox">` + visible `<label>`):
     - `localStorage` key includes `learnerId:pathId:stepId:instructionsDigest` (a short hash of the ordered instruction strings) so revisions to the same step start with a fresh checklist.
     - Store checked integer indices only; wrap storage access in `try/catch` to tolerate blocked or corrupt storage.
     - Without JS, renders as a clean numbered `<ol>` with zero broken controls.
   - Keep **Done when** (`completion_criterion`) in a distinct verification callout directly above the **Mark complete** button.
   - Render the full path as a clean vertical stepper: completed steps compact/expandable (`<details>`), active step expanded, upcoming steps showing target skill + duration.
   - Keep **optional exercises** actionable even after all required steps are complete, and preserve D7's `DailyBudgetService` focus-before-touch order, zero-step handling, and unchanged step estimates/status.

---

## 3. Feature 2: Target- & Learning-Focused Framing (Less CV-Heavy)

### Problem
Right now, the dashboard, gap page, and step rationales spend too much copy repeating the learner's CV background instead of centering on the target stack, missing skills, and upcoming outcomes.

### Desired Behavior
- **Lead with the target, not the CV:**
  - Every primary view leads with: **agreed outcome / goal**, **target skills to master**, **progress**, and **the next concrete action**.
  - Prior CV experience appears as a compact secondary transfer/fast-track note, never as a multi-sentence biography recap.
- **Concrete contracts:**
  1. **Dashboard (`HomeController` + `resources/views/home.blade.php`):**
     - Extend `HomeController` to compute and pass:
       - `$progressSummary` via `ProgressService` (matching path-page rules for completed count, required total, remaining minutes, completion state, and open optional exercises),
       - `$targetSkillLabels` (explicit `RequirementSource::Target` skill labels when present, falling back to non-excluded outcome requirement skill labels for concrete natural-language goals that have zero `Target` requirements),
       - `$topKnownSkillLabels` (up to 6 known skill labels from the learner's profile).
     - Render **Active Goal & Next Exercise** as the top hero section (outcome, target skill badges, `<x-progress-bar>`, next actionable step + CTA). Keep draft outcome/gap CTA, no-path state, completed state, and open optional exercises reachable.
     - Render **Profile** as a compact secondary card (skill count + top known skill pills + link to `/profile` for full summary/editing).
  2. **Target-First Rationales (`LlmPromptBuilder` + `CapabilityLibrary` + `BasicPathGenerator`):**
     - Update `LlmPromptBuilder::personalizePath`: write `rationale` in 1–2 concise sentences explaining **what target capability this step unlocks**, referencing prior experience briefly only when it justifies a skip or transfer.
     - Update both `CapabilityLibrary` rationales AND `BasicPathGenerator`'s intro rationale composition (which currently prepends raw evidence ahead of the target rationale) so target learning value leads while preserving the exact transfer evidence phrases asserted by `Walkthrough5Test`.
  3. **Gap Page (`resources/views/gap/show.blade.php`):**
     - Lead with a clean **Learning Target Summary** header (agreed outcome + capability/skill counts using deduplicated labels).
     - Preserve **all four** gap states clearly:
       1. **To practice** (primary section, expanded),
       2. **Needs clarification** (highlighted with inline quick-answer + skip controls),
       3. **Already covered (fast-tracked)** (compact secondary section showing supporting evidence),
       4. **Out of scope** (compact section preserving **Restore** buttons and essential-scope warnings / narrow-outcome actions per `Walkthrough4Test` and `GapPageTest`).
     - Preserve D21's editable fallback outcome link on draft fallback goals (hidden once the goal is under way).

---

## 4. Feature 3: Pre-Selected Known Skills & Searchable Catalog Picker

### Problem
After importing a CV or editing Profile, visiting `/goals/new` (`goals.create`) renders 100 unchecked rows because `GoalController::create()` only passes `['skills' => $this->catalog()]` and `goals/create.blade.php` only reads `old('known_skill_ids', [])`.

### Desired Behavior
1. **Route & Dedicated Form Marker:**
   - Route remains `GET /goals/new` (`goals.create`).
   - Because **both** forms on `/goals/new` (catalog picker + natural-language description) submit `_token`, add a dedicated hidden marker to the catalog form:
     ```html
     <input type="hidden" name="goal_form" value="catalog">
     ```
   - Selection restoration rules in `goals/create.blade.php`:
     - **Fresh GET or failed description submission (`old('goal_form') !== 'catalog'`):** Pre-check `known_skill_ids[]` from `$profileKnownSkillIds` and `target_skill_ids[]` from `$profileTargetSkillIds` (the current learner's saved catalog `LearnerSkill` rows where `skill_id !== null`).
     - **Failed catalog form submission (`old('goal_form') === 'catalog'`):** Restore `old('known_skill_ids', [])` and `old('target_skill_ids', [])` **independently** (so clearing all boxes in either group stays cleared instead of snapping back to profile defaults), normalize string/integer IDs safely, and intersect with current catalog IDs.
2. **Overlap & Unchecking Semantics:**
   - Allow checking **both** `Already known` and `To learn` on the same skill row (existing capability preserved).
   - Unchecking a pre-selected `Already known` or `To learn` box affects **only** this new goal submission; it does **not** delete or downgrade saved `LearnerSkill` rows, levels, or evidence in the profile. Show a short helper line with a direct link to `/profile` for editing or removing profile skills.
   - Keep existing `GapService` behavior for overlapping skills (including fully-covered outcome evidence and refine-goal offer).
3. **Profile Origin Badges, Counts & Instant Search:**
   - Render a `From profile` badge on any catalog skill currently present in the learner's profile — indicating **origin** independently of whether the checkbox is currently toggled.
   - Display dynamic summary counts derived from the catalog and checked boxes (e.g., `N known selected · M to learn`) plus client-side filter controls:
     - Search box (`Filter skills by name...`) with an explicit empty-results message when no skill matches,
     - Filter buttons (`All`, `From profile`, `To learn`).
   - Use native `<input type="checkbox">` and `<button type="button">` controls. Hide non-matching rows with the `hidden` attribute (keeping all inputs in the DOM) so form submission preserves selections hidden by an active filter. Must work 100% with JavaScript disabled.
4. **Tests (`GoalFlowTest`):**
   - Add tests covering: pre-selected known/target skills after CV/profile save, clearing either group on failed catalog submit, malformed non-integer input handling, failed description submission still keeping profile defaults on catalog form, learner switching updating defaults, and one skill marked with both intents.

---

## 5. Feature 4: Professional Visual Design System (Zero-Build)

### Aesthetic Direction
**Clean Light Editorial SaaS** (inspired by Linear, Stripe Docs, and Vercel light mode): high contrast (WCAG AA compliant), crisp borders, elevated white cards on a subtle off-white canvas, clean typography, and immediate visual hierarchy at 1280×800 and 360px.

### Design Tokens (`public/css/app.css`)
- **Surfaces & Ink:**
  - Canvas `--bg-canvas: #f8fafc` · Surface `--bg-surface: #ffffff` · Subtle `--bg-subtle: #f1f5f9`
  - Border `--border: #e2e8f0` · Strong border `--border-strong: #cbd5e1`
  - Ink primary `--ink-primary: #0f172a` · Secondary `--ink-secondary: #334155` · Muted `--ink-muted: #64748b`
  - Preserve V1 custom-property aliases (`--color-text`, `--color-muted`, `--color-bg`, `--color-surface`, `--color-border`, `--color-primary`, `--radius`, `--space`) mapped to the new tokens so parallel tasks and existing `@push('styles')` blocks never break.
- **Brand & Semantic Accents (WCAG AA checked):**
  - Primary (Indigo): `#4f46e5`, hover `#4338ca`, tint `#eef2ff`, border `#c7d2fe`
  - Success (Emerald): text `#047857` (passes AA on `#ecfdf5` tint!), border `#a7f3d0`
  - Warning (Amber): text `#92400e`, tint `#fffbeb`, border `#fde68a`
  - Danger (Rose): text `#be123c`, tint `#fff1f2`, border `#fecdd3`
  - Info (Blue): text `#1d4ed8`, tint `#eff6ff`, border `#bfdbfe`
- **Typography & Elevation:**
  - Local/system sans stack (`ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif`) and system monospace (`ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace`) — zero external CDN font requests.
  - Tight display headings (`letter-spacing: -0.02em`), `font-variant-numeric: tabular-nums` on durations/percentages, subtle shadows (`--shadow-sm`, `--shadow-md`), consistent radii (`6px` / `10px` / `14px` / `9999px`).

### Core Layout, Components & Full Page Coverage
1. **Header & 4-Step Journey Bar (`resources/views/layouts/app.blade.php`):**
   - Clean wrapping header (works down to 360px): brand mark, main nav, active learner pill + Switch link, Review link, LLM status pill + outage toggle.
   - Compact **4-step journey bar** below header when a learner is selected:
     `1. Profile` → `2. Goal` → `3. Skill Gap` → `4. Learning Path`
     reflecting actual saved milestones for the currently viewed goal (falling back to current goal), with `aria-current="step"` on the active stage.
2. **Shared Blade Components (`resources/views/components/`):**
   - Upgrade `card.blade.php`, `badge.blade.php`, `alert.blade.php` while **preserving all existing prop names and attribute merging** (`title`, `tone`, `type`, `$attributes`).
   - Add `progress-bar.blade.php` with published props (`completed`, `total`, `remainingMinutes`, optional `label`).
3. **Full Page Visual Pass (ALL views included):**
   - `home.blade.php`, `learners/index.blade.php`
   - `profile/import.blade.php`, `profile/draft.blade.php`, `profile/show.blade.php`
   - `goals/create.blade.php`, `goals/outcome.blade.php`, `goals/edit.blade.php`
   - `gap/show.blade.php`
   - `path/show.blade.php`, `revisions/preview.blade.php`
   - `review/index.blade.php`, `proposals/index.blade.php`, `proposals/_form.blade.php`
   - `budget/_form.blade.php` (preserving Daily Budget widget layout and behavior)

---

## 6. Fleet Plan Structure (3 Steps, 5 Tasks, Single Owner Per Shared File)

**Ownership note (D17 V2 amendment):** Record an owner-approved V2 decision (`D22`) in `docs/decisions.md` authorizing single-owner V2 updates to the shared shell/CSS files (`public/css/app.css`, `resources/views/layouts/app.blade.php`, shared components) and publish explicit `Files` and `Produces` blocks before branching.

### Preflight (Before Step 1)
- Update `.worklog/README.md` with concise V2 decision notes folded into existing `D1`–`D7` entries (keeping total lines well under 200) and record V2 ownership (`D22`) in `docs/decisions.md`.

### Step 1 — Foundation (3 parallel tasks, disjoint write sets)
- **V2-1 (`Decision: D1`) — Design System, Layout Shell & Shared Components**
  - Owns: `public/css/app.css`, `resources/views/layouts/app.blade.php`, `resources/views/components/{card,badge,alert,progress-bar}.blade.php`, `tests/Feature/Shell/LlmOutageToggleTest.php`.
  - Preserves existing component props/attributes and V1 CSS token aliases so V2-3 runs cleanly against the V1 shell; publishes `<x-progress-bar>` props for V2-4.
- **V2-2 (`Decision: D5`, `Decision: D6`) — Guided Step Instructions, Target-Focused Prompts & Revision Backend**
  - Owns: `database/migrations/2026_12_20_000300_add_instructions_to_learning_steps_table.php`, `app/Models/LearningStep.php`, `app/Data/PlannedStep.php`, `app/Services/Capabilities/{ExerciseTemplate,CapabilityLibrary}.php`, `app/Services/Path/{BasicPathGenerator,PlannedStepValidator,PathGenerationService,PathRevisionService,RevisionFlowService}.php`, `app/Services/Llm/{LlmPromptBuilder,LlmResponseValidator}.php`, `tests/Support/FakeLlmClient.php`, `tests/Unit/Data/DtoRoundTripTest.php`, `tests/Unit/Llm/LlmResponseValidatorTest.php`, `tests/Unit/Capabilities/CapabilityLibraryTest.php`, `tests/Feature/Path/{BasicPathGeneratorTest,PathGenerationServiceTest,PathRevisionServiceTest,RevisionFlowServiceTest,RevisionFlowTest}.php`, `tests/Feature/Acceptance/Walkthrough7Test.php`.
  - Delivers the complete `instructions` pipeline (DB migration, DTO, strict 3–5 validation, fallback generation, revision `linked()` + fingerprint + `differs()`/`fill()`, fixture updates, and target-first rationale wording).
- **V2-3 (`Decision: D2`) — Pre-Selected Known/Target Skills & Searchable Goal Picker**
  - Owns: `app/Http/Controllers/GoalController.php` (`create()`), `resources/views/goals/create.blade.php` (page-local CSS/JS, `goal_form=catalog` marker, profile badges, live filter), `tests/Feature/Goals/GoalFlowTest.php`.

### Step 2 — Full Page Polish & Integration (1 task after Step 1 merges)
- **V2-4 (`Decision: D1`, `Decision: D4`, `Decision: D6`, `Decision: D7`) — Guided Path Stepper, Target-First Dashboard & All-Page Visual Polish**
  - Owns: `app/Http/Controllers/HomeController.php`, `app/Http/Controllers/RevisionController.php`, `resources/views/home.blade.php`, `resources/views/learners/index.blade.php`, `resources/views/profile/{import,draft,show}.blade.php`, `resources/views/goals/{outcome,edit}.blade.php`, `resources/views/gap/show.blade.php`, `resources/views/path/show.blade.php`, `resources/views/revisions/preview.blade.php`, `resources/views/review/index.blade.php`, `resources/views/proposals/{index,_form}.blade.php`, `resources/views/budget/_form.blade.php`, plus affected UI tests (`tests/Feature/Shell/LearnerSwitchTest.php`, `tests/Feature/Path/PathPageTest.php`, `tests/Feature/Gap/GapPageTest.php`, `tests/Feature/Budget/DailyBudgetTest.php`, `tests/Feature/Acceptance/Walkthrough1Test.php`, `tests/Feature/Acceptance/Walkthrough5Test.php`).
  - Preserves `GoalFlowTest` hooks on `goals/outcome.blade.php`, D21 fallback outcome link on `gap/show.blade.php`, D7 focus-before-visit order, and `#next-exercise` behavioral assertions.

### Step 3 — V2 Acceptance & Submission Gate (1 task after Step 2 merges)
- **V2-5 (`Decision: D1`, `Decision: D6`) — Dedicated V2 Acceptance Suite, Worklog Wrap-Up & Audit**
  - Owns: `tests/Feature/Acceptance/V2UxAcceptanceTest.php` (seeding `SkillCatalogSeeder` under D19 and using fakes for LLM calls), `.worklog/README.md` final `Looking back` polish (< 200 lines).
  - Runs `./scripts/check-submission.sh`, verifies V2 commit trailers on `baseline..HEAD` use only `D1`–`D7`, and verifies no secrets, emails, or local paths were introduced.

---

## 7. V2 Acceptance & Pre-Submission Checklist

1. **Guided steps in both modes:** Newly generated steps (both live/fake LLM and Basic fallback) render 3–5 concrete unnumbered strings inside `<ol>` distinct from the mission summary and completion criterion; legacy steps render cleanly without invented actions; revisions carry `instructions` through preview, fingerprint, and apply while retaining completed credit.
2. **Target-first clarity:** Dashboard and learning path lead with agreed outcome, target skill labels, progress bar, and next step; gap page preserves all 4 states including **Out of scope** + **Restore**; prior CV experience appears as concise transfer context.
3. **Pre-selected known/target skills:** Importing a CV and visiting `/goals/new` shows saved profile skills pre-checked with `From profile` badges; failed description submit preserves profile defaults; failed catalog submit restores each group independently (including empty arrays); overlap works; unchecking never mutates saved profile records.
4. **Browser & responsive pass (360px & 1280px):** All pages (including `goals/edit`, `proposals/*`, `budget/*`) share the Light Editorial SaaS design system with AA contrast (`#047857` on `#ecfdf5`), keyboard focus, `aria-current` journey bar, working empty-filter state, hidden-selection submission, and full no-JS usability.
5. **Submission gates & runtime verification:**
   - `./scripts/check-submission.sh` green (Pint, Larastan level 6 with 0 errors, all 448+ PHPUnit tests passing, `.worklog/README.md` < 200 lines).
   - Independent trailer audit on V2 range (`baseline..HEAD`) confirms only `Decision: D1`–`D7` trailers.
   - Manual privacy review of staged diffs, fictional CV fixtures, demo recording, and any exported agent logs.
   - Before final submission, verify PHP 8.3 floor (`composer install`, `composer check-platform-reqs`, `./scripts/check-submission.sh`) if a PHP 8.3 runtime is available.
