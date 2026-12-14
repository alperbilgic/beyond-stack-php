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

Requirements: PHP 8.3+ (with `pdo_sqlite`, `mbstring`, `xml`, `fileinfo`, `iconv`, `zlib`) and Composer.

```bash
composer setup        # install, create .env and the SQLite database, migrate
php artisan db:seed   # load the skills.json catalog and two fictional learners
php artisan serve
```

Then open `http://127.0.0.1:8000` and choose a learner.

### PHP Upload Limits (needed for 5 MB PDF CVs)

The app accepts PDF CVs up to 5 MB, but PHP's default `upload_max_filesize` is 2M, which rejects larger files before the app sees them. PHP needs at least `upload_max_filesize=6M` and `post_max_size=8M`. These are the recommended settings:

```ini
upload_max_filesize=6M
post_max_size=16M
display_errors=Off
```

The wider `post_max_size` and `display_errors=Off` matter because a request over `post_max_size` never reaches the form: with `display_errors` on, the built-in server answers 200 with a PHP warning and, in debug mode, an error page instead of the app's message.

Either add these lines to the `php.ini` that `php --ini` reports and restart the server, or apply them to one run:

```bash
ini_dir=$(mktemp -d)
printf 'upload_max_filesize=6M\npost_max_size=16M\ndisplay_errors=Off\n' > "$ini_dir/uploads.ini"
PHP_INI_SCAN_DIR="$PHP_INI_SCAN_DIR:$ini_dir" php artisan serve
```

(`php -d ... artisan serve` does not work: the flags do not reach the server process.)

### Learners and Sample CVs

There is no login. Switch learners from the header, or add your own.

| Seeded learner | Background |
|---|---|
| Django API Builder | Built and maintained REST APIs with Django and SQL |
| API Consumer | Consumed REST APIs from a React frontend; no server routes yet |

Give both the same task API goal to compare their gaps and first exercises.

To try CV import, open **Profile**, then the CV import page (`/profile/import`). Besides a PDF upload or pasted text, it offers two fictional sample CVs, **Django API Builder** and **API Consumer** (`resources/cv-samples/`).

### Unlisted Skills and the Review Queue

A skill that is not in the catalog can be proposed as known or as a learning target. A proposed target is usable at once as a private pending item with no catalog relationships. Proposing a name the catalog already has points to the catalog skill instead.

`/review` (**Review** in the header) lists pending proposals, with no roles or permissions: **Approve** adds a catalog skill, **Match** links an existing one, **Decline** records a reason. The learner sees the status and reason, can rename or remove a declined item, and after approval can preview the path changes. A review adds no proficiency claim and keeps completed exercises.

### Daily Time Budget

The path page has an optional daily budget, for example 20 minutes (1 to 480; empty means full pace). When the next exercise is longer, the page shows a focus such as "Today's 20-minute focus: part 1 of 3" with the same outcome and completion criterion. A shorter exercise is not split, and a part does not complete the exercise on its own. After missed days the page says "Welcome back: your next exercise is ready"; there are no streaks and nothing resets.

### Optional LLM Configuration

The service works out of the box in deterministic fallback mode (`LLM_ENABLED=false`). To enable live LLM personalization with any OpenAI-compatible API, edit `.env` (never commit `.env`):

```env
LLM_ENABLED=true
LLM_BASE_URL=https://api.openai.com/v1
LLM_API_KEY=your-key-here
LLM_MODEL=gpt-4o-mini
```

To test failure and recovery with the LLM enabled:

- **Simulate outage** in the header (needs a selected learner) fails every LLM call for your session until you choose **End simulated outage**.
- `LLM_FORCE_FAILURE=true` in `.env` does the same for everyone; the header then shows "Set by configuration".

While the LLM is unavailable, the screens say so and use the deterministic fallback. A path built that way is labeled `Basic path (LLM unavailable)`; after the LLM is back, **Retry personalization** shows a preview to apply, and completed work keeps its credit.

## Verification

Run formatting, static analysis, and automated tests in one command:

```bash
composer check
```

Run the seven acceptance walkthroughs from the product spec:

```bash
php artisan test --filter=Acceptance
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
