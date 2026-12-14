# Work log

Key architectural and product decisions made while building this solution, linked to commits via `Decision: D<n>` trailers.

## About your build

| | |
|---|---|
| Stack you built in | PHP (PHP 8.3+, developed on PHP 8.5, Laravel 13, SQLite, Blade) |
| Interface (API, CLI, UI, other) | Web UI (server-rendered Blade) |
| Coding agent(s) and model(s) | Fleet orchestrator with Claude Code (Opus, Sonnet), Codex (GPT) and Antigravity (Gemini 4) |
| LLM used in the agent feature | OpenAI-compatible HTTP API with deterministic PHP fallback |
| Extensions built, if any | Unlisted skill review queue, daily 20-minute time budget |

## Decisions

### D1. Choose Laravel 13, SQLite, Blade, and strict PHP quality gates

- **When:** day 1
- **Area:** architecture, tooling
- **Context:** Assigned distance `Close` from Python allowed TypeScript (Node.js) or PHP. Needed an idiomatic PHP setup that runs locally with one command and enforces code quality across agent-authored commits.
- **Options considered:** TypeScript (Node.js) vs PHP (Slim/vanilla PHP vs Laravel 13 with SQLite and Blade).
- **Choice:** PHP with Laravel 13, SQLite, server-rendered Blade templates (no Node build step required), `smalot/pdfparser`, Laravel Pint (`declare_strict_types`), Larastan level 6, and PHPUnit wired into `composer check`. In V2, upgraded to a zero-build Light Editorial SaaS design system (`public/css/app.css`, WCAG AA contrast, 4-step journey bar, `<x-progress-bar>`, all pages styled).
- **Why:** PHP genuinely stretches outside my daily stack (Python/DRF + React). Laravel provides idiomatic migrations, Form Requests, HTTP retries, and feature testing out of the box, while SQLite + Blade keep local setup frictionless for reviewers. Trade-off: heavier framework footprint than micro-frameworks.
- **Agent's role:** Asked the agent to audit starter-kit rules, install PHP/Composer, scaffold Laravel 13, write `docs/engineering-spec.md`, `AGENTS.md`, and submission hygiene scripts. Steered the setup to pre-assign Decision IDs (`D1`–`D7`) and forbid squash/rebase so parallel implementation tasks preserve worklog traceability.
- **Commits:** see `git log --grep='Decision: D1'`
- **Looking back:** The gates paid off, but reviews caught commits made before a green `composer check`, and parallel worktrees broke each other through a linked `vendor` and a shared PHPStan cache. V2 taught that the gates cannot see layout or contrast: review found contrast and colour-only faults in the new design system, and long unbroken names still widen some pages at 360 px.

### D2. Switchable learner profiles without login; raw CV text is never kept

- **When:** day 1
- **Area:** data, privacy
- **Context:** Reviewers need to compare two learners at once, and a CV holds personal data that the app does not need after the profile is built.
- **Options considered:**
  - Accounts with passwords and email addresses.
  - Learner profiles stored in SQLite and picked through the session, with no login.
- **Choice:** Switchable profiles held in the session, with two seeded fictional learners (a Django API builder and an API consumer). A CV comes from a text PDF (`smalot/pdfparser`), pasted text or a built-in fictional sample. It becomes a temporary draft; only the structured fields the learner confirms are saved, and the uploaded file and raw text are discarded. An unreadable PDF or no match shows a way to retry or enter skills manually. In V2, `/goals/new` pre-selects saved profile known/target skills (without mutating profile rows on uncheck) behind a dedicated `goal_form=catalog` marker and adds client-side catalog filtering.
- **Why:** No login means no passwords or real emails to protect, and the seeded learners make the experience comparison usable on first boot. Trade-off: anyone using the app can open any profile, so it suits a local demo only.
- **Agent's role:** A planning agent turned engineering spec §3.1 into the schema and shared contracts that the profile tasks build against.
- **Commits:** see `git log --grep='Decision: D2'`
- **Looking back:** "Discard the raw CV" was harder than it read: reviews found it could survive in flashed input, the saved summary or LLM-written fields. The excerpt guard still misses reworded copies. In V2, pre-checking saved skills was safe because a goal submit only adds rows; the catalog marker was needed so a cleared box stays cleared after an error.

### D3. Import the skill catalog with its ids; review unlisted skills

- **When:** day 1
- **Area:** domain, catalog
- **Context:** `skills.json` is the required source of skills, yet learners will name skills it does not contain and must not be blocked by that.
- **Options considered:**
  - Accept only catalog skills.
  - Add unlisted names straight to the catalog.
  - Keep them private and pending until reviewed.
- **Choice:** Import `skills.json` idempotently, keeping each `id`, `name` and `parent_id`; approved additions get higher ids. A graph service walks parents, children and siblings. An unlisted skill is usable at once as a private pending item, marked as having no catalog relationships. A plain `/review` page approves (new catalog skill), matches (existing skill) or declines (with a reason). Reviews add no proficiency claim and keep completed exercises.
- **Why:** Original ids keep the data traceable to the starter file, and review stops duplicates and typos from entering the catalog. Trade-off: a second kind of skill that gap analysis has to handle.
- **Agent's role:** A planning agent turned engineering spec §3.2 into the tables, relations and proposal states.
- **Commits:** see `git log --grep='Decision: D3'`
- **Looking back:** Keeping `capability_key` across approve and match preserved credit; reviews caught rename and re-propose sequences that took over or duplicated a requirement.

### D4. Explainable gap analysis over a curated capability library

- **When:** day 1
- **Area:** domain logic
- **Context:** The learner must see what carries over and what needs practice, correct it, and get the same core behavior when no LLM is available. Catalog names alone do not say what an outcome requires.
- **Options considered:**
  - Let the LLM decide requirements and skips from free text.
  - Derive requirements from the `skills.json` parent/child graph alone.
  - A curated, typed PHP capability library that LLM output is validated against.
- **Choice:** Four skill levels (`unknown`, `follow_example`, `work_independently`, `guide_others`). Each requirement is `carries_over`, `needs_practice` or `uncertain`, or `excluded` by a scope edit. Ask a clarifying question only when the answer changes an exercise, and allow skipping it. Support three edits: "I already know X", "X is out of scope", "Also learn Y". `CapabilityLibrary` maps outcome keywords to capabilities with prerequisites and exercise variants; unmatched outcomes and unlisted skills get generic or custom ones. In V2, dashboard, gap view, and rationales lead with target skills and outcomes while keeping prior experience as concise transfer context and preserving all four gap states.
- **Why:** Walkthroughs 1–6 must pass with the LLM off, and typed code is testable and checked by PHPStan. Trade-off: the library covers only the outcomes someone curated.
- **Agent's role:** A planning agent turned engineering spec §3.3 into these rules and shared contracts before any domain code was written.
- **Commits:** see `git log --grep='Decision: D4'`
- **Looking back:** Walkthroughs pass with the LLM off, but reviews caught recalculation dropping a chosen target, and keyword matching stays coarse (any "API" outcome matches the Laravel endpoint). Regrouping the gap page in V2 changed no classification, yet review caught its summary counts disappearing when everything was out of scope.

### D5. Optional LLM behind one interface, with deterministic fallbacks

- **When:** day 1
- **Area:** agent feature, resilience
- **Context:** The LLM has to improve CV extraction, goal interpretation and path personalization, and none of these may block the learner when a call fails.
- **Options considered:**
  - A vendor SDK, which ties the app to one provider and adds a dependency.
  - A small client on Laravel's HTTP client for any OpenAI-compatible endpoint.
- **Choice:** `LlmClientInterface` with an OpenAI-compatible client configured in `.env`, a timeout, retries on transient errors and strict response validation. Disabled, forced outage, transport error and invalid response all count as unavailable. Each feature then says so on screen and takes its deterministic path: catalog matcher for CVs; goal interpretation keeps the raw goal text, lets the learner write the outcome and pick skills, and offers a labeled "Basic suggestion (LLM unavailable)" when one exists; and a `Basic path (LLM unavailable)` with **Retry personalization**. In V2, path prompts and validators strictly require 3–5 unnumbered, target-focused `instructions` per new step (with fallback on invalid lists) and exclude CV quotes/identifiers.
- **Why:** Provider choice stays a configuration change, and a bad response is never partly saved. Trade-off: the fallbacks are plainer than LLM output and are extra code to maintain.
- **Agent's role:** A planning agent fixed the interface, failure reasons and on-screen behavior in the shared contracts so parallel workers build against the same names.
- **Commits:** see `git log --grep='Decision: D5'`
- **Looking back:** The fallback was the easy part. A slow provider was not: the call had to move out of the database transaction and needed a longer PHP time limit. V2's instruction rule showed that "3–5 unnumbered strings" needs an exact definition: reviews found unspaced list markers and invisible characters passing as text.

### D6. Keep completed credit by outcome when a path changes

- **When:** day 1
- **Area:** progress, revisions
- **Context:** The goal, gap, catalog or LLM availability can change after the learner has finished exercises, and that work must not be lost.
- **Options considered:**
  - Replace the path on every change.
  - Append new steps and never remove any.
  - Match steps by a stable outcome key and preview the difference first.
- **Choice:** Each step stores a stable `outcome_key`, such as `laravel:list-endpoint`, with its exercise, rationale, estimate, completion criterion, status and order, plus (in V2) nullable JSON `instructions` for 3–5 sequential micro-steps rendered as an interactive stepper checklist. A change first produces a preview listing added, removed, revised (including instructions diffs) and retained completed steps. Applying it keeps credit, exercise, and instructions for every completed step whose outcome still applies and adds new outcomes as pending steps. The progress view shows the next step and the time left.
- **Why:** The learner sees what will change before it does, and a reworded exercise does not erase finished work. Trade-off: every path generator must produce the same key for the same outcome.
- **Agent's role:** A planning agent turned engineering spec §3.5 into the path and step tables and the revision contract.
- **Commits:** see `git log --grep='Decision: D6'`
- **Looking back:** Stable outcome keys held. Preview and apply did not at first: reviews found previews that wrote data and an apply that could save an unseen revision. Adding instructions in V2 meant carrying them through comparison, fingerprint and apply, while a completed step keeps the ones it was done with. The checklist script still has no automated test.

### D7. Fit the next exercise to a daily budget and resume after missed days

- **When:** day 1
- **Area:** Optional extension for exercise pacing and continuity.
- **Context:** A learner with 20 minutes may need a smaller exercise to make progress toward the same outcome.
- **Options considered:**
  - Keep the full exercise as the only option.
  - Offer an optional daily budget with a smaller increment toward the same outcome.
- **Choice:** Default to full pace. With a daily budget, offer a focused increment when the next exercise exceeds the time available. After a missed day, keep completed work and highlight the next ready exercise.
- **Why:** Learners can use the time they have today and continue without a missed-day penalty when they return.
- **Agent's role:** Logged the extension specified in engineering spec §3.6 ahead of its implementation in the final step, as scheduled in D11.
- **Commits:** see `git log --grep='Decision: D7'`
- **Looking back:** Focused tests check that the split leaves step minutes and status alone and copes with no step left. The catch: compute the focus before recording the visit, or "Welcome back" is lost.
