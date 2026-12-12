# Beyond Stack — Personal Learning Paths

A personal learning-path service built for the **Go Beyond Your Stack** challenge.

A developer brings a CV and a concrete goal (a role, project, or new stack) and gets an experience-aware skill gap analysis, actionable exercises, progress tracking with credit-preserving revisions, and graceful fallback when LLM calls fail.

## Stack

- **Assigned distance:** Close (from Python)
- **Built in:** **PHP** (PHP 8.3+ / Laravel 13, SQLite, server-rendered Blade templates)
- **PDF extraction:** `smalot/pdfparser`
- **Quality gates:** Laravel Pint, Larastan (PHPStan level 6), PHPUnit

## Core Capabilities

1. **Skill profile** — CV upload (PDF or text) to editable draft + manual editing; persists confirmed skills, levels, and experience while discarding raw CV text.
2. **Gap analysis** — Built on `skills.json` (`id`, `name`, `parent_id` catalog graph), distinguishing skills that carry over, need practice, or need clarification, with adding/removing skills and unlisted skill proposals.
3. **Learning path** — Ordered, observable exercises with rationale, estimated duration, and completion criteria tailored to prior experience.
4. **Progress check** — Step completion, next exercise, remaining time, and revision preview/apply that preserves completed credit when goals or gaps change.
5. **Agent feature & failure resilience** — LLM-assisted CV extraction, goal interpretation, and exercise personalization behind a strict schema-validated client with retry and deterministic fallback paths.

## Running Locally

Requirements: PHP 8.3+ (with `pdo_sqlite`, `mbstring`, `xml`) and Composer.

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed
php artisan serve
```

Then open `http://127.0.0.1:8000`.

### Optional LLM Configuration

The service works out of the box in deterministic fallback mode (`LLM_ENABLED=false`). To enable live LLM personalization with any OpenAI-compatible API, edit `.env` (never commit `.env`):

```env
LLM_ENABLED=true
LLM_BASE_URL=https://api.openai.com/v1
LLM_API_KEY=your-key-here
LLM_MODEL=gpt-4o-mini
```

Set `LLM_FORCE_FAILURE=true` (or use the in-app outage toggle) to test failure recovery and fallback paths.

## Verification

Run formatting, static analysis, and automated tests in one command:

```bash
composer check
```

Run hackathon submission hygiene checks (worklog line limit, `Decision:` trailers, secret/path scan, and `composer check`):

```bash
./scripts/check-submission.sh
```

## Project Docs & Process Artifacts

- `docs/product-spec.md` — Product promise, learner journey, and 7-step acceptance walkthrough.
- `docs/engineering-spec.md` — Architecture, data model, LLM resilience contract, and Decision ID map (`D1`–`D7`).
- `.worklog/README.md` — Chronological decision log linked to git commits via `Decision: D<n>` trailers.
- `AGENTS.md` — Coding agent instructions and quality rules.
- `skills.json` — Starter skill taxonomy graph.
