# Decisions

Binding for every Fleet worker and reviewer. D1–D7 mirror `docs/engineering-spec.md` §6 and are the only ids a commit trailer (`Decision: D<n>`) may name, because the trailer must match `.worklog/README.md`. D8 and later are planning decisions: they bind the code but never appear in a commit trailer. Fold a planning decision into the worklog entry of the D1–D7 area it belongs to.

## Decided

- D1: Tooling and architecture: PHP 8.3+ with `declare(strict_types=1)`, Laravel 13, SQLite, Blade with no Node build, Pint, Larastan level 6, PHPUnit, all behind `composer check`. Reason: engineering spec §2.
- D2: Data and privacy: switchable learner profiles held in the session, no login. Two seeded fictional learners. CV from a text PDF, pasted text or a built-in sample. The uploaded file and the raw text are never persisted. Reason: engineering spec §3.1.
- D3: Catalog: root `skills.json` imported idempotently with its original ids, a graph service, unlisted skill proposals and a `/review` queue (approve, match, decline). Reason: engineering spec §3.2.
- D4: Gap analysis: the four-value `SkillLevel` enum, classification as carries_over, needs_practice or uncertain (excluded for scope edits), clarifying questions only when the answer changes an exercise, and the three learner edits. Reason: engineering spec §3.3.
- D5: Agent: `LlmClientInterface` with an OpenAI-compatible HTTP client, retry, strict response validation and a deterministic fallback for each of the three calls. Reason: engineering spec §3.4.
- D6: Progress: steps with stable `outcome_key`, a revision preview (added, removed, revised, retained_completed) before applying, and completed credit kept while its outcome still applies. Reason: engineering spec §3.5.
- D7: Extension: daily time budget (20-minute mode) and missed-day continuity, built after the core walkthroughs pass. Reason: engineering spec §3.6.
- D8: `AGENTS.md` loses its Laravel Boost bootstrap block and gets short project rules. Laravel Boost is not installed. Reason: parallel workers would each run `composer require` and the interactive `boost:install`, which conflicts in `composer.json` and rewrites the rules files.
- D9: Worklog ownership: in each step, at most one task lists `.worklog/README.md` in its Files block and writes it. Entries go in one step before the step whose code first names that decision in a trailer, so every entry precedes its code: step 1 writes D4 and D5, step 2 writes D2, D3 and D6, step 7 writes D7, and the final task fills "Looking back" and the build table. Reason: one shared file would serialize every step, and "logged at the time it is made, or earlier" must hold whatever the merge order inside a step.
- D10: Acceptance walkthrough tests are one file per walkthrough: `tests/Feature/Acceptance/Walkthrough{1..7}Test.php`, each written by the task that completes that walkthrough. Engineering spec §5 is updated to match. Reason: one shared test file would serialize parallel feature tasks.
- D11: D7 (daily budget) is in this plan, in the last step, with no pause. Reason: owner choice.
- D12: Deterministic domain knowledge lives in a curated, typed PHP capability library (`App\Services\Capabilities\CapabilityLibrary`). It maps outcome keywords to capabilities (outcome_key, catalog skill names, required level, reason, prerequisites, exercise variants intro, port and practice). Unmatched outcomes and unlisted skills get generic or custom capabilities. LLM output is validated against it. Reason: the product must pass walkthroughs 1–6 with `LLM_ENABLED=false`, and typed code is testable and checked by PHPStan.
- D13: Delivery: one pull request per task (`[pr] publish = "task"`), merged with `git merge --no-ff`. No CI exists (`.github/` is absent), so `[pr] ci = false` and the full check runs locally at checkpoints and in the last step. Reason: per-step delivery makes `orch merge` rebase task branches, which engineering spec §1.5 forbids.
- D14: Model routing: Claude (opus, sonnet), Codex (gpt) and Antigravity (agy-neon, agy-argon) develop and review. Sonnet runs the step orchestrators. A row is reviewed by a model from a different vendor. A row with a non-Claude reviewer uses `review_skill = "none"`, because `code-review` exists only in Claude Code. Reason: owner choice.
- D15: Usage limits: `[defaults] fallback = "sonnet"`, `[review] escalate = "opus"`. Reason: owner choice.
- D16: An unavailable LLM covers disabled, forced outage, transport error and an invalid response. In that case every LLM feature takes its deterministic path and says so on screen. CV extraction uses the catalog matcher. Goal interpretation keeps the raw text, offers the library's suggestion labeled "Basic suggestion (LLM unavailable)" when one exists, and lets the learner write the outcome and pick skills. Path generation produces a path labeled exactly `Basic path (LLM unavailable)` with a **Retry personalization** button. Reason: walkthrough 2 needs a proposed outcome with the LLM off, and walkthrough 7 needs the manual route.
- D17: Shared files are written once and never edited by later feature tasks. `routes/web.php` requires every `routes/web/*.php` in sorted order. The layout `resources/views/layouts/app.blade.php`, `public/css/app.css`, `database/seeders/DatabaseSeeder.php` and `bootstrap/providers.php` each have one owning task. A feature adds its own route file, views and, if needed, a stylesheet pushed with `@push('styles')`. Reason: hot files would serialize the steps.
- D18: All names shared between plans are fixed in `docs/plans/00-contracts.md`. A task may consume only what that file or an earlier task's Produces line names. Reason: parallel workers must not invent shared names twice.

## Open

## Standing rules

- A review and fix loop continues without asking the owner while each round finds fewer problems.
- Small choices inside a task's scope (naming, internal structure, UI copy) are decided by the fleet orchestrator, following Laravel conventions and this file.
- A red step check (fast, lint, affected or full) gets a fix round on the responsible row without asking.
- A task that wants to add a composer dependency stops and asks the owner.
- The fleet orchestrator is the decision maker. It answers questions to unblock steps and does not ask the owner. When it cannot answer, it consults Fable 5.2 or GPT Astra 6.2 (`fr consult`) to get the answer. Permission and trust dialogs, and changing or dropping an item under `## Decided`, stay with the owner.
- The fleet orchestrator checks CI on every pull request (`gh pr checks`; the repository has no CI yet, so the local checks Fleet ran are the gate) and merges the pull requests itself, owner-authorized on 2026-12-14. It always uses a merge commit (`gh pr merge --merge`), never squash or rebase, and merges parents before the pull requests stacked on them.
- The fleet orchestrator never stops a step or a task. It unblocks whatever blocks them: a fix round, `[review] escalate`, a usage-limit fallback, a consult, or a re-plan of the row within the decisions above.
- The fleet orchestrator stops only when the whole plan is finished and the final report is written.
- The fleet orchestrator compacts its own context between steps: after a step closes and its pull requests are merged, before the next step starts. It first writes the state it needs to continue (step closed, merged PRs, open items) so nothing is lost.
