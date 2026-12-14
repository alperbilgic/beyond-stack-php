# PROFILE: CV import and skill profile Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Read `docs/plans/00-contracts.md` and `docs/decisions.md` first.

**Goal:** Product spec journey §1. Upload a text PDF, paste text or load a sample, review an editable draft, continue with unknown levels left unknown, and reopen and correct the profile later. The raw CV is never persisted.

**Architecture:** `CvTextExtractor` (PDF to text), `CvDraftService` (LLM extraction with a deterministic matcher fallback; the draft lives in the session), `ProfileService` (persists confirmed fields). Thin controllers and Blade views.

**Tech Stack:** `smalot/pdfparser` (already required), Laravel session, Form Requests.

**Spec:** `docs/product-spec.md` §1, `docs/engineering-spec.md` §3.1, decisions D2, D16.

## Global Constraints

See `docs/plans/00-contracts.md`. The upload limit is 5 MB, `mimes:pdf`. The uploaded file is read from its temporary path and never moved, stored or logged. The extracted text never reaches the database, logs or the persisted session after confirm.

## Review Focus

Review Focus item 2 (bad CV input) is tested in Tasks 1 and 2. Item 1 (cross-learner ids) is tested for `learnerSkill` in Task 2.

---

### Task 1: CV extraction, deterministic draft and profile persistence

**Files:**
- Create: `app/Services/Profile/CvTextExtractor.php`, `app/Services/Profile/UnreadableCvException.php`, `app/Services/Profile/DeterministicCvExtractor.php`, `app/Services/Profile/CvDraftService.php`, `app/Services/Profile/ProfileService.php`
- Create: `resources/cv-samples/django-api-builder.txt`, `resources/cv-samples/api-consumer.txt`
- Test: `tests/Feature/Profile/CvDraftServiceTest.php`, `tests/Feature/Profile/CvTextExtractorTest.php`, `tests/Feature/Profile/ProfileServiceTest.php`, `tests/Fixtures/cv-text.pdf`, `tests/Fixtures/cv-image-only.pdf`

**Interfaces:**
- Consumes: BASE Task 4 (`SkillMatcher::findInText`, `SkillCatalogSeeder`), BASE Task 3 (`Learner`, `LearnerSkill`), BASE Task 2 (`CvExtractionResult`, `CvDraftSkill`, `LlmClientInterface`, `FakeLlmClient`, `LearnerContext`)
- Produces: `CvTextExtractor::fromUpload`, `UnreadableCvException`, `CvDraftService::extract`, `CvDraftService::store`, `CvDraftService::current`, `CvDraftService::discard`, `ProfileService::confirmDraft`, `ProfileService::setSkill`, `ProfileService::removeSkill`, `ProfileService::context`, the sample CVs

- [ ] **Step 1: Write the failing tests**:
  - `test_deterministic_extraction_matches_catalog_and_levels`: with the LLM disabled, `extract()` on "Built REST APIs with Django and SQL for four years. Mentioned Docker once." gives skills {REST API, Django, SQL, Docker}. REST API and Django have suggested level `WorkIndependently` and evidence containing "Built", because a build verb shares the sentence. Docker is `Unknown`, because a mention alone leaves proficiency unconfirmed. `usedFallback` is true and `fallbackReason` is `Disabled`.
  - `test_llm_extraction_used_when_available`: `FakeLlmClient::bind()->willExtract($r)` makes `extract()` return `$r`.
  - `test_llm_failure_falls_back_to_matcher`: `failWith(Transport)` gives a deterministic result with `fallbackReason` `Transport`.
  - `test_no_match_yields_empty_skills`: "Gardening and poetry" gives `skills === []`.
  - `test_pdf_text_extraction` (fixture `cv-text.pdf` containing "Django"), and `test_image_only_pdf_throws_unreadable` (fixture without a text layer).
  - `test_upload_is_not_stored`: after `fromUpload`, `Storage::disk('local')->allFiles()` is empty.
  - `test_confirm_draft_persists_skills_and_discards_session`: unknown levels stay `Unknown`, `session('cv_draft')` is null afterwards, and no column in any table contains the raw text sentinel "SENTINEL-RAW-CV".
  - `test_set_and_remove_skill`, `test_context_snapshot`.
  - Generate the two PDF fixtures once with a few lines of PHP and commit them. Each is under 5 KB and fictional.
- [ ] **Step 2: Run** `php artisan test --filter=Profile` and expect it to fail.
- [ ] **Step 3: Implement**. `DeterministicCvExtractor` splits the text into sentences and runs `SkillMatcher::findInText` on each. A sentence with built, implemented, developed, designed, maintained or led gives level `WorkIndependently`. One with "consumed", "used" or "followed" gives `FollowExample`. Otherwise the level is `Unknown`. Each experience note is a sentence with a build verb, at most 5, each at most 200 characters. `CvDraftService::extract` tries `LlmClientInterface::extractProfileFromCv` and catches `LlmUnavailableException` to fall back. `store` saves only `toArray()` of the result, never the raw text.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(profile): CV extraction with deterministic fallback, profile persistence" -m "Decision: D2"`

### Task 2: CV import and profile review screens

**Files:**
- Create: `routes/web/profile.php`
- Create: `app/Http/Controllers/CvImportController.php`, `app/Http/Controllers/ProfileDraftController.php`, `app/Http/Controllers/ProfileController.php`
- Create: `app/Http/Requests/ImportCvRequest.php`, `app/Http/Requests/UpdateDraftRequest.php`, `app/Http/Requests/LearnerSkillRequest.php`
- Create: `resources/views/profile/import.blade.php`, `resources/views/profile/draft.blade.php`, `resources/views/profile/show.blade.php`
- Test: `tests/Feature/Profile/CvImportFlowTest.php`, `tests/Feature/Profile/ProfileEditTest.php`

**Interfaces:**
- Consumes: PROFILE Task 1 (`CvDraftService`, `ProfileService`, `CvTextExtractor`), BASE Task 5 (`CurrentLearner`, `layouts.app`, `learner` middleware)
- Produces: `GET /profile/import`, `POST /profile/import`, `GET /profile/draft`, `PUT /profile/draft`, `POST /profile/draft/confirm`, `GET /profile`, `POST /profile/skills`, `PUT /profile/skills/{learnerSkill}`, `DELETE /profile/skills/{learnerSkill}`

- [ ] **Step 1: Write the failing tests**:
  - `test_paste_text_shows_editable_draft`: posting `cv_text` redirects to `profile.draft`. The draft lists Django, REST API and SQL, each with a level select defaulting to its suggestion, plus Remove and Add controls.
  - `test_sample_cv_loads`: `sample=django-api-builder`.
  - `test_correct_remove_add_then_continue`: change one match (Django to Flask), remove SQL, add PHP at Unknown, then confirm. The profile holds Flask, REST API and PHP (Unknown). The draft session is gone and the redirect goes to `goals.create` when that route exists, else to `profile.show`.
  - `test_continue_without_rating_keeps_unknown`.
  - `test_bad_inputs_show_recovery`: a non-PDF upload, an empty paste, a 6 MB PDF, the image-only PDF and no catalog match each show the text "We couldn't read any skills" with links "Try again" and "Enter skills manually". Afterwards `Storage::allFiles()` is empty and no learner skill was created.
  - `test_manual_entry_without_cv`: `profile.show` allows adding a catalog skill with intent and level.
  - `test_profile_reopens_with_saved_skills`.
  - `test_other_learners_skill_is_404`: updating or deleting learner B's `LearnerSkill` while A is selected gives 404.
- [ ] **Step 2: Run** `php artisan test --filter='CvImportFlowTest|ProfileEditTest'` and expect it to fail.
- [ ] **Step 3: Implement** the routes per `00-contracts.md`, behind the `learner` middleware. The import page has three options: upload a PDF, paste text, use a sample CV. The draft page shows each skill (catalog match or "not in catalog"), its level select with "Unknown" allowed, the evidence, and the experience notes as an editable textarea. Its primary button is **Continue to goals** and its secondary button is **Save corrections**. A draft from fallback shows `<x-alert type="info">` with "Skills were matched without the AI assistant." Route-model binding of `learnerSkill` is scoped to the current learner.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(profile): CV import, draft review and profile editing screens" -m "Decision: D2"`
