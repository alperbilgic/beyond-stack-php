# REVIEW: Unlisted skills and the review queue Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Read `docs/plans/00-contracts.md` and `docs/decisions.md` (D3) first.

**Goal:** Product spec journey §2, "Missing catalog entry". A learner proposes an unlisted skill for either list. A learning target is usable at once as a private pending target. One designated reviewer approves, matches or declines it. Completed work is preserved and path changes are previewed.

**Architecture:** `ProposalService` (domain rules) and the screens: propose forms, the learner's proposal list, and the `/review` queue with no RBAC.

**Tech Stack:** Laravel, Blade.

**Spec:** `docs/product-spec.md` §2, `docs/engineering-spec.md` §3.2.

## Global Constraints

See `docs/plans/00-contracts.md`. A learning target never adds a proficiency claim: its level stays `Unknown` and its intent `Target`.

## Review Focus

Item 5 (duplicate proposals and repeated approvals) is tested in Task 1. Item 1 (cross-learner proposal ids) is tested in Task 2.

---

### Task 1: ProposalService

**Files:**
- Create: `app/Services/Review/ProposalService.php`
- Test: `tests/Feature/Review/ProposalServiceTest.php`

**Interfaces:**
- Consumes: BASE Task 4 (`SkillMatcher::findByName`, `SkillGraphService`), BASE Task 3 (`SkillProposal`, `Skill`, `LearnerSkill`, `GoalRequirement`, `LearningStep`), GAP Task 1 (`GapService::recalculate`), PATH Task 3 (`PathRevisionService::preview`)
- Produces: `ProposalService::propose`, `ProposalService::approve`, `ProposalService::match`, `ProposalService::decline`, `ProposalService::rename`, `ProposalService::remove`

- [ ] **Step 1: Write the failing tests**:
  - `test_propose_target_is_usable_immediately`: `propose($l, 'Htmx', Target, $goal)` creates a pending proposal, a learner skill (no skill_id, custom_name "Htmx", level `Unknown`, intent `Target`) and a goal requirement (source `Target`, `skill_proposal_id` set, `capability_key` `custom:htmx`).
  - `test_propose_existing_catalog_name_returns_skill`: `propose($l, 'laravel', Target)` returns the catalog `Skill` 4 and creates no proposal.
  - `test_approve_creates_catalog_skill_and_relinks_once`: the new `Skill` has `is_catalog` true and an id above 1336. The learner skill, requirement and steps point to it. There is exactly one learner skill with intent `Target` for it, its level is still `Unknown`, and a completed step stays `Completed` with the same `outcome_key`.
  - `test_match_links_existing_without_duplicate`: when the learner already targets Laravel, matching an "Laravel framework" proposal to Laravel leaves one learner skill and one requirement for Laravel. A completed step keeps its credit.
  - `test_approve_or_match_twice_is_noop`: the second call throws `\DomainException` and changes nothing.
  - `test_decline_records_reason_and_keeps_private_item`: the status is `Declined`, the reason is stored, and the learner's custom item is still there.
  - `test_rename_and_remove_declined_item`: rename updates the proposal, learner skill and requirement names. Remove deletes the learner skill and requirement but keeps completed steps.
  - `test_known_proposal_approval_keeps_learner_level`: a known proposal at `FollowExample` stays at `FollowExample`.
- [ ] **Step 2: Run** `php artisan test --filter=ProposalServiceTest` and expect it to fail.
- [ ] **Step 3: Implement** in transactions. Relinking sets `skill_id`, clears `custom_name` on the learner skill and requirement, and keeps `capability_key` and steps' `outcome_key` unchanged, so credit is kept. The path change is not applied here. The learner previews it through `revision.preview?source=review`.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(review): unlisted skill proposals with approve, match and decline" -m "Decision: D3"`

### Task 2: Proposal and review queue screens, plus walkthrough 3

**Files:**
- Create: `routes/web/proposals.php`
- Create: `app/Http/Controllers/ProposalController.php`, `app/Http/Controllers/ReviewController.php`, `app/Http/Requests/StoreProposalRequest.php`, `app/Http/Requests/RenameProposalRequest.php`, `app/Http/Requests/MatchProposalRequest.php`, `app/Http/Requests/DeclineProposalRequest.php`
- Create: `resources/views/proposals/_form.blade.php`, `resources/views/proposals/index.blade.php`, `resources/views/review/index.blade.php`
- Test: `tests/Feature/Review/ReviewQueueTest.php`, `tests/Feature/Acceptance/Walkthrough3Test.php`

**Interfaces:**
- Consumes: REVIEW Task 1 (`ProposalService`), PATH Task 4 (`GET /goals/{goal}/revision`), GAP Task 3 (`GET /goals/{goal}/gap`), BASE Task 5 (`layouts.app`, `CurrentLearner`)
- Produces: `POST /proposals`, `PATCH /proposals/{proposal}`, `DELETE /proposals/{proposal}`, `GET /review`, `POST /review/{proposal}/approve`, `POST /review/{proposal}/match`, `POST /review/{proposal}/decline`, `proposals._form` partial

- [ ] **Step 1: Write the failing tests**:
  - `ReviewQueueTest`:
    - `test_queue_lists_pending_with_actions`: Approve, Match (a catalog select), and Decline (reason required).
    - `test_learner_sees_status_and_reviewer_reason`.
    - `test_declined_item_can_be_renamed_or_removed`.
    - `test_after_approval_learner_is_offered_revision_preview`: "Preview path changes" links to `revision.preview` with `source=review`.
    - `test_other_learners_proposal_is_404` for update and delete.
    - `test_existing_catalog_name_redirects_with_suggestion`: "Laravel is already in the catalog".
  - `Walkthrough3Test` (product walkthrough 3): use the unlisted "Htmx" as the sole target and define an outcome. The gap shows the no-relationships notice. Build the path and complete its first exercise while the proposal is pending. Approve it, or in a second case match it to an existing skill: exactly one learning target, the completion retained, and no new proficiency claim. A separate proposal is declined: the learner sees the status and reason and can rename or remove it.
- [ ] **Step 2: Run** `php artisan test --filter='ReviewQueueTest|Walkthrough3Test'` and expect it to fail.
- [ ] **Step 3: Implement** the routes, controllers and views. `proposals._form` can be included from any page with an `intent` and an optional `goal_id`. The learner's proposal list is at the top of `proposals/index`. `/review` is outside the `learner` middleware.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(review): proposal forms, learner status and /review queue; walkthrough 3" -m "Decision: D3"`
