# Project rules

These rules bind every agent and contributor. Read `docs/product-spec.md`, `docs/engineering-spec.md`, `docs/decisions.md` and `docs/plans/00-contracts.md` before planning or changing code. Shared names come from the contracts file, used exactly.

## Stack (D1)

- PHP 8.3+, Laravel 13, SQLite and server-rendered Blade. No Vite, Node build or JS framework.
- `declare(strict_types=1);` in every PHP file under `app/`, `database/`, `routes/` and `tests/`.
- Pint, Larastan level 6 and PHPUnit, all behind `composer check`.

## Where code goes

- `app/Enums`: string-backed enums.
- `app/Data`: readonly DTOs.
- `app/Models`: Eloquent models.
- `app/Services/<Area>`: domain logic.
- `app/Support`: cross-cutting helpers.
- `app/Http/Requests`: validation. Controllers stay thin.
- `routes/web/<feature>.php`: one route file per feature.

## Checks and commits

- Run `composer check` before every commit. It must be green.
- End every commit message with `Decision: D<n>`, one line per decision. Only D1–D7 are allowed, matching `.worklog/README.md`.
- Never squash, rebase or amend shared commits, and never force-push. Integrate with `git merge`.

## Never

- Commit `.env`, API keys or tokens, real names, email addresses or absolute local paths. Use fictional learners and CVs only.
- Add a composer dependency without asking the owner.
- Install or use Laravel Boost.
