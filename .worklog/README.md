# Work log

Key architectural and product decisions made while building this solution, linked to commits via `Decision: D<n>` trailers.

## About your build

| | |
|---|---|
| Stack you built in | PHP (PHP 8.6, Laravel 13, SQLite, Blade) |
| Interface (API, CLI, UI, other) | Web UI (server-rendered Blade) |
| Coding agent(s) and model(s) | Antigravity CLI (Gemini 4 / Claude Sonnet) + Fleet orchestrator |
| LLM used in the agent feature | OpenAI-compatible HTTP API with deterministic PHP fallback |
| Extensions built, if any | Planned: unlisted skill review queue, daily 20-minute time budget |

## Decisions

### D1. Choose Laravel 13, SQLite, Blade, and strict PHP quality gates

- **When:** day 1
- **Area:** architecture, tooling
- **Context:** Assigned distance `Close` from Python allowed TypeScript (Node.js) or PHP. Needed an idiomatic PHP setup that runs locally with one command and enforces code quality across agent-authored commits.
- **Options considered:** TypeScript (Node.js) vs PHP (Slim/vanilla PHP vs Laravel 13 with SQLite and Blade).
- **Choice:** PHP with Laravel 13, SQLite, server-rendered Blade templates (no Node build step required), `smalot/pdfparser`, Laravel Pint (`declare_strict_types`), Larastan level 6, and PHPUnit wired into `composer check`.
- **Why:** PHP genuinely stretches outside my daily stack (Python/DRF + React). Laravel provides idiomatic migrations, Form Requests, HTTP retries, and feature testing out of the box, while SQLite + Blade keep local setup frictionless for reviewers. Trade-off: heavier framework footprint than micro-frameworks.
- **Agent's role:** Asked the agent to audit starter-kit rules, install PHP/Composer, scaffold Laravel 13, write `docs/engineering-spec.md`, `AGENTS.md`, and submission hygiene scripts. Steered the setup to pre-assign Decision IDs (`D1`–`D7`) and forbid squash/rebase so parallel implementation tasks preserve worklog traceability.
- **Commits:** *(recorded in `Decision: D1` commits)*
- **Looking back:** Starting with `composer check` and `check-submission.sh` before domain coding keeps every later commit idiomatic and verifiable.
