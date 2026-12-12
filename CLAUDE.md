# CLAUDE.md

Read and follow `AGENTS.md`, `docs/product-spec.md`, and `docs/engineering-spec.md` before planning or making changes in this repository.

Key reminders:
- Stack is strictly **PHP (Laravel 13 + SQLite + Blade)**.
- Run `composer check` before every commit.
- Never `squash`, `rebase`, `amend` shared commits, or `force-push`.
- End every commit message with `Decision: D<n>` matching `.worklog/README.md`.
- Never commit `.env`, API keys, emails, or local filesystem paths.
