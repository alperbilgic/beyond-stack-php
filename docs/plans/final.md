# FINAL: Submission readiness Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:verification-before-completion. Read `docs/plans/00-contracts.md` and `docs/decisions.md` (D9) first.

**Goal:** The README, worklog and submission checks match what was built.

**Architecture:** Docs only. No app code.

**Tech Stack:** Markdown, `scripts/check-submission.sh`.

**Spec:** `docs/engineering-spec.md` §1.5, §6.

## Global Constraints

See `docs/plans/00-contracts.md`. The worklog stays under 200 lines. There are no absolute local paths.

## Review Focus

`scripts/check-submission.sh` passes on the integration branch.

---

### Task 1: README, worklog wrap-up and submission check

**Files:**
- Modify: `README.md`
- Modify: `.worklog/README.md`

**Interfaces:**
- Consumes: ACCEPT Task 1, PATH Task 4, REVIEW Task 1
- Produces: final README and worklog

- [ ] **Step 1: README**. Describe the run steps (`composer setup`, then `php artisan db:seed`, then `php artisan serve`), the two seeded learners, the sample CVs, the `/review` page, the LLM outage toggle and `LLM_FORCE_FAILURE`, the daily budget, and how to run walkthroughs 1–7 (`php artisan test --filter=Acceptance`). Keep the existing structure.
- [ ] **Step 2: Worklog**. In "About your build", list the extensions built: unlisted skill review queue and daily 20-minute budget. In each entry D1–D7, fill "Commits" with "see `git log --grep='Decision: D<n>'`" and a 1–2 line "Looking back" grounded in what the reports and reviews found. Check with `wc -l .worklog/README.md` (under 200).
- [ ] **Step 3: Verify**: run `./scripts/check-submission.sh` in your worktree. The Decision trailer and path scans must pass and `composer check` must be green. When a non-merge commit lacks a trailer, or a tracked file holds a local path, report it with the sha or the file. Do not rewrite history.
- [ ] **Step 4: Commit**: `git commit -m "docs: README and worklog wrap-up for submission" -m "Decision: D1"`
