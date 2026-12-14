# Engineering & Hackathon Specification

Technical architecture, quality gates, and hackathon compliance rules for implementing [`docs/product-spec.md`](product-spec.md).

Use this document together with `docs/product-spec.md` and `AGENTS.md` when generating implementation plans and executing tasks.

---

## 1. Challenge Constraints (Non-Negotiable)

Derived from the starter kit (`README.md`, `STACK_TIERS.md`, `.worklog/README.md`, `skills.json`):

1. **Assigned stack:** Distance `Close` -> **PHP**. All application logic, backend services, persistence, and UI rendering must be idiomatic PHP. Do not introduce a secondary backend language.
2. **Skill catalog source of truth:** Root `skills.json` (100 skills with `id`, `name`, `parent_id`) must be imported into the database and used as the starting point for skill matching and gap analysis.
3. **Five core capabilities (all must work end-to-end on screen):**
   - Skill profile (skills, levels, experience, goal — saved and reopenable)
   - Gap analysis (starting from `skills.json`, with adding/removing skills)
   - Learning path (ordered exercises, rationale, estimated duration, observable completion criterion)
   - Progress check (mark done, next step, time left, and what happens when the path changes)
   - Agent feature (LLM meaningfully improves the experience AND degrades gracefully when LLM calls fail)
4. **Scoring priorities:**
   - All five core capabilities demonstrated working
   - Idiomatic PHP code quality (strict typing, clean domain boundaries, Laravel conventions, static analysis, tests)
   - Agent feature quality, explicitly including failure handling and recovery
5. **Git & worklog integrity:**
   - Never `squash`, `rebase`, or `force-push` commits. Merge branches with standard merge commits (`git merge --no-ff`) or fast-forward without rewriting history.
   - Log every major decision in `.worklog/README.md` at the time it is made (same commit as first implementing code, or earlier), never retroactively at the end.
   - Keep `.worklog/README.md` strictly **under 200 lines** and remove the template example.
   - End every commit message with a trailer line matching the decision(s) it implements:
     ```text
     Decision: D1
     ```
6. **Security & privacy:**
   - Never commit `.env`, API keys, tokens, personal names, email addresses, account IDs, or local absolute filesystem paths in code, seeders, docs, worklog, or exported agent logs.

---

## 2. Technology Stack & Tooling (`D1`)

| Layer | Choice | Notes |
|---|---|---|
| Language | PHP 8.x (`declare(strict_types=1);` everywhere in `app/` and `tests/`) | Strict types, readonly DTOs, backed enums |
| Framework | Laravel (latest compatible skeleton) | Idiomatic MVC + Services + Form Requests + Migrations |
| Database | SQLite (`database/database.sqlite`) | Zero external DB service; easy single-command local run |
| UI | Server-rendered Blade templates + clean self-contained CSS (`public/css/app.css`) | Zero Node/Vite build step required for judges running locally |
| PDF extraction | `smalot/pdfparser` | Pure PHP text-based PDF parsing; paired with text paste & sample CVs |
| Formatter | Laravel Pint (`vendor/bin/pint`) | Shared `pint.json` config checked on every commit |
| Static analysis | Larastan / PHPStan (`vendor/bin/phpstan`) | `phpstan.neon` at level 6+ |
| Tests | PHPUnit (`php artisan test`) | Unit + Feature + 7 Acceptance Walkthrough tests |

**Single verification command:**
```bash
composer check
```
Must run Pint (`--test`), PHPStan, and `php artisan test` with zero errors.

---

## 3. Product Scope Alignment & Architectural Decisions

### 3.1 Learner Identity & CV Privacy (`D2`)
- **No login wall:** Use switchable learner profiles persisted in SQLite and selected via session (zero passwords or real emails).
- **Seeded fictional learners** (enables Acceptance Walkthrough #5 immediately on first boot):
  1. *Django API Builder* — built REST APIs with Django & SQL (for skip/porting comparison).
  2. *API Consumer* — consumed REST APIs from frontend, has not implemented server routes yet.
- **CV import & retention:**
  - Support uploading a text-based PDF (`smalot/pdfparser`), pasting CV text, or loading a built-in fictional sample CV.
  - Extract a structured draft (`skills`, `suggested_level`, `experience_notes`) into temporary draft state.
  - Once the learner continues or confirms, persist only the structured profile fields and **discard the uploaded file and raw extracted text**.
  - Unreadable PDFs or zero matches show a clear recovery prompt to retry or enter skills manually.

### 3.2 Skill Catalog & Unlisted Skill Proposals (`D3`)
- `SkillCatalogImporter` idempotently loads root `skills.json` preserving original `id`, `name`, and `parent_id`.
- `SkillGraphService` exposes parent/child traversal, ancestor chains, and sibling/related skills for gap discovery.
- **Private pending targets & minimal review queue:**
  - Any learner can propose an unlisted skill as a known skill or learning target.
  - A proposed learning target is immediately usable as a private pending target — even as the sole skill in a goal — with a clear indicator that it has no catalog relationships yet.
  - A lightweight `/review` page (no complex RBAC) lists pending proposals and supports:
    - **Approve** -> creates a new catalog skill and links the learner's target once (no proficiency claim added).
    - **Match** -> links the proposal to an existing catalog skill without duplicating entries.
    - **Decline** -> records reviewer reason, leaves the learner's private item editable/removable.
  - All review outcomes preserve completed exercises and preview path revisions before applying if catalog relationships change the path.

### 3.3 Skill Levels, Gap Analysis & Carryover Rules (`D4`)
- Backed enum `SkillLevel`:
  - `unknown` — Mentioned or unrated (allowed without blocking progress)
  - `follow_example` — Can follow a worked example
  - `work_independently` — Can work independently
  - `guide_others` — Can guide someone else
- `GapAnalyzer` workflow:
  1. Decompose agreed observable outcome into required capabilities and candidate `skills.json` skills.
  2. Compare each requirement against learner's confirmed skills and experience notes.
  3. Classify each requirement as: `carries_over` (eligible for skip/porting), `needs_practice`, or `uncertain`.
  4. Ask targeted clarifying questions **only** when the answer changes an exercise (e.g., *"Have you implemented an endpoint yourself?"*); always allow skipping the question (defaulting to an optional intro exercise).
  5. Support learner edits cleanly:
     - *"I already know X"* -> updates learner profile at confirmed level and recalculates gap.
     - *"X is out of scope"* -> excludes requirement from this goal only (warns if essential to the agreed outcome, offering to narrow outcome or restore skill).
     - *"Also learn Y"* -> adds target skill and shows updated gap.
  6. If profile already covers the outcome, display supporting evidence and offer to refine/stretch the goal.

### 3.4 LLM Integration, Structured Validation & Fallback (`D5`)
- Abstract behind `App\Services\Llm\LlmClientInterface`:
  - `extractProfileFromCv(string $cvText, array $catalogSkills): CvExtractionResult`
  - `interpretGoal(string $rawGoal, array $selectedSkills, array $catalogSkills): GoalInterpretationResult`
  - `personalizePath(LearnerContext $context, GoalContext $goal, GapReport $gap): PersonalizedPathResult`
- **Provider implementation (`OpenAiCompatibleLlmClient`):**
  - Configured strictly via `.env`: `LLM_ENABLED`, `LLM_BASE_URL`, `LLM_API_KEY`, `LLM_MODEL`, `LLM_TIMEOUT_SECONDS` (default `15`), `LLM_MAX_RETRIES` (default `2`), `LLM_FORCE_FAILURE` (default `false`).
  - Works with OpenAI or any OpenAI-compatible endpoint (OpenRouter, Groq, local Ollama, etc.) without code changes.
  - Uses Laravel `Http::timeout(...)->retry(...)` for transient failures (`429`, `5xx`, connection/timeout).
  - Validates every LLM response against strict DTO/schema rules; malformed JSON or missing required fields triggers the same graceful fallback as a network error.
- **Deterministic Fallback (`BasicPathGenerator` + rule-based helpers):**
  - **CV extraction failure:** Falls back to deterministic keyword/catalog matcher against `skills.json` + manual editing.
  - **Goal interpretation failure:** Preserves raw goal text, lets learner edit the observable outcome and pick skills manually.
  - **Path generation failure:** Generates a usable, ordered **Basic Path** from the confirmed gap (respecting learner edits, experience skips, and catalog prerequisites), explicitly labeled `Basic path (LLM unavailable)` with a one-click **Retry personalization** button.
- **Demo & test failure switch:** Session/UI toggle (or `LLM_FORCE_FAILURE=true`) to simulate LLM outage on screen for Walkthrough #7.

### 3.5 Progress Check, Path Revisions & Credit Retention (`D6`)
- Each `LearningStep` stores:
  - `skill_id` (nullable if private unlisted skill) / `custom_skill_name`
  - `outcome_key` (stable semantic key identifying what learning outcome the step proves, e.g., `laravel:list-endpoint`)
  - `title`, `exercise_prompt`, `rationale`, `estimated_minutes`, `completion_criterion`
  - `status` (`pending`, `completed`, `skipped`), `completed_at`, `sort_order`
- Progress view shows: completed steps, next actionable step, remaining estimated minutes, and completion summary when all steps are done.
- **Revision preview & apply (`PathRevisionService`):**
  - Whenever goal, gap, catalog review, or retry-personalization changes the path, generate a **preview diff** listing `added`, `removed`, `revised`, and `retained_completed` steps before applying.
  - When applied: any completed step whose `outcome_key` (or skill + outcome equivalence) still applies keeps its `completed` credit; new outcomes (e.g., adding authentication) appear as new pending steps alongside completed work.

### 3.6 Extension: Daily Time Budget & Missed-Day Resilience (`D7`)
- Tie-breaker extension built after core Walkthrough 1–7 pass:
  - Learner can set an optional daily time budget (default full pace, or e.g., **20 minutes/day**).
  - Exercises exceeding the budget can be focused/split into bite-sized 20-minute increments advancing the same outcome.
  - Tracks current day / session continuity so returning after a missed day highlights the next ready exercise without resetting progress or punishing streaks.

---

## 4. Suggested Data Model (SQLite Migrations)

Keep schema normalized, simple, and fully backed by Laravel migrations + factories:

- `skills`: `id` (PK from `skills.json`, auto-increment for approved additions), `name`, `parent_id` (nullable FK -> `skills.id`), `is_catalog` (bool), `timestamps`
- `learners`: `id`, `slug` (unique), `display_name`, `experience_summary`, `daily_budget_minutes` (nullable int), `timestamps`
- `learner_skills`: `id`, `learner_id`, `skill_id` (nullable FK), `custom_name` (nullable), `level` (enum), `intent` (`known`|`target`), `evidence_note` (nullable), `timestamps`
- `skill_proposals`: `id`, `learner_id`, `proposed_name`, `intent` (`known`|`target`), `status` (`pending`|`approved`|`matched`|`declined`), `resolved_skill_id` (nullable FK), `reviewer_reason` (nullable), `timestamps`
- `goals`: `id`, `learner_id`, `raw_input`, `agreed_outcome`, `scope_notes`, `goal_type` (`role`|`project`|`stack`), `status` (`draft`|`active`|`completed`), `timestamps`
- `goal_requirements`: `id`, `goal_id`, `skill_id` (nullable FK), `skill_proposal_id` (nullable FK), `custom_skill_name` (nullable), `required_level` (enum), `reason`, `gap_status` (`carries_over`|`needs_practice`|`uncertain`|`excluded`), `skip_reason` (nullable), `clarification_question` (nullable), `clarification_answer` (nullable), `is_essential` (bool), `timestamps`
- `learning_paths`: `id`, `goal_id`, `generation_mode` (`personalized`|`basic_fallback`), `fallback_reason` (nullable), `total_estimated_minutes`, `status` (`active`|`completed`), `timestamps`
- `learning_steps`: `id`, `learning_path_id`, `goal_requirement_id` (nullable), `outcome_key`, `skill_label`, `title`, `exercise`, `rationale`, `estimated_minutes`, `completion_criterion`, `status` (`pending`|`completed`|`skipped`), `sort_order`, `completed_at` (nullable), `timestamps`

---

## 5. Mandatory Acceptance Test Matrix

Implement automated Feature tests covering every item in `docs/product-spec.md` § Acceptance walkthrough (`tests/Feature/Acceptance/Walkthrough1Test.php` … `Walkthrough7Test.php`, one per walkthrough):

1. **Walkthrough 1 (CV import & partial levels):** Import CV mentioning Django, REST APIs, SQL; correct one match; proceed without rating SQL; confirm raw CV text is discarded and learner reaches first exercise.
2. **Walkthrough 2 (Catalog target vs concrete goal):** Select Laravel from catalog and edit proposed outcome; separately enter concrete project goal and go straight to gap preview; save and reopen profile, goal, and agreed outcome.
3. **Walkthrough 3 (Unlisted skill & review outcomes):** Add unlisted skill as sole target, define outcome, complete first exercise while pending; approve/match proposal -> verify single learning target, retained completion, no new proficiency claim; test separate declined proposal -> verify reason shown and learner can rename/remove.
4. **Walkthrough 4 (Gap edits & full coverage):** Mark skill as known (updates profile + gap) and exclude a goal-only requirement (respects goal scope without mutating profile); verify essential-skill warning; verify fully covered outcome explains supporting evidence.
5. **Walkthrough 5 (Two-learner experience differentiation):** Same task API outcome for *Django API Builder* vs *API Consumer*; verify first exercises differ, builder skips intro HTTP practice, and both see experience-based explanations.
6. **Walkthrough 6 (Progress & revision with retained credit):** Complete list endpoint step; return to next step; add authentication to goal; preview revision diff; apply revision; verify completed list endpoint remains completed alongside new auth step.
7. **Walkthrough 7 (LLM failure & retry personalization):** Disable/fail LLM during goal interpretation -> finish manually; fail LLM during path generation -> receive labeled basic path; complete a basic exercise; re-enable LLM and retry personalization -> verify completed work still counts.

---

## 6. Decision ID Map & Fleet Orchestration Rules

To keep `.worklog/README.md` clean, chronological, and **under 200 lines** across parallel tasks, bind every implementation phase to these pre-assigned Decision IDs:

| ID | Area | Scope |
|---|---|---|
| `D1` | Tooling & Architecture | PHP/Laravel + SQLite + Blade + Pint/PHPStan + `composer check` |
| `D2` | Data & Privacy | Switchable learner profiles, CV PDF/text extraction, discarding raw CV text |
| `D3` | Domain & Catalog | `skills.json` import, skill graph traversal, unlisted skill proposals & `/review` queue |
| `D4` | Domain Logic | Gap analysis, skill levels, carryover/skip logic, clarifying questions, scope edits |
| `D5` | Agent & Resilience | `LlmClientInterface`, OpenAI-compatible HTTP client, retry, schema validation & deterministic fallback |
| `D6` | Progress & Revisions | Step completion, revision diff preview, completed-credit retention on path changes |
| `D7` | Extension | Daily time budget (20-min mode) & missed-day continuity |

### Fleet Planner & Worker Rules
- Every implementation task MUST name its Decision ID (`D1`–`D7`).
- Add a decision entry to `.worklog/README.md` in the **first commit** (or an earlier commit) that implements that decision. Keep each entry concise (~12–16 lines) so total file length stays **under 200 lines**.
- Every commit message MUST end with `Decision: D<n>` (one trailer per line if multiple decisions apply).
- **Never squash, rebase, or force-push.** When integrating task branches, use normal merge commits (`git merge --no-ff`).
- Run `composer check` before every commit.
- Run `./scripts/check-submission.sh` before final submission.
