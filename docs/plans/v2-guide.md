# GUIDE: Guided step instructions, target-first rationales and revision backend Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Read `docs/v2-ux-spec.md` §2 and §3.2, `docs/plans/00-contracts.md` (DTOs, capability library, § V2 contracts) and `docs/decisions.md` (D5, D6, D12, D16, D22, D23) first.

**Goal:** Spec V2 features 1 and 2 (backend). Every newly generated step carries 3–5 ordered micro-steps (`instructions`) next to a concise `exercise` mission, in both LLM and basic modes, and revisions carry them through preview, fingerprint and apply. Rationales lead with the target capability.

**Architecture:** Add-only nullable JSON column `learning_steps.instructions`. `PlannedStep` and `ExerciseTemplate` gain a trailing `array $instructions = []`, so every existing constructor call still compiles. The library supplies instructions for basic paths; the LLM contract requires them; `PlannedStepValidator` and `LlmResponseValidator` reject a non-empty plan whose steps lack 3–5 of them, which falls back to `BasicPathGenerator` exactly like any invalid response (D16). Legacy rows keep `null` and read as `[]`.

**Tech Stack:** Laravel migrations and casts, readonly DTOs, PHPUnit, `Http::fake()`.

**Spec:** `docs/v2-ux-spec.md` §2 (technical contract 1–4), §3 concrete contract 2.

## Global Constraints

See `docs/plans/00-contracts.md`. Instructions are trimmed, nonblank, unnumbered strings (no leading `1.`, `1)`, `-` or `*`), never quote CV text or personal identifiers. Keep every existing `exercise`, `title` and `completionCriterion` string in `CapabilityLibrary` unchanged; Walkthrough 5's evidence phrases ("Built REST endpoints with Django", "Consumed REST APIs from the frontend") stay inside the rationale.

## Review Focus

1. An LLM step whose `instructions` is missing, not a list, holds a non-string or blank entry, has 2 or 6 entries, or is numbered ("1. Do x") falls back to the basic path and persists nothing from the response.
2. A V1 database with existing `learning_steps` rows migrates, and those rows render with `instructionList() === []`.
3. A revision whose only change is the instructions of a pending step shows as revised, applies, and a preview prepared before such a change is rejected as stale.
4. A completed step carried over by `outcome_key` keeps its stored `exercise`, `instructions`, `completed_at` and credit even when the candidate's instructions differ.
5. `null` and `[]` stored instructions compare equal, so a legacy path does not show every step as revised.

---

### Task 1: V2-2: Guided step instructions pipeline, target-first rationales and revision continuity

**Files:**
- Create: `database/migrations/2026_12_20_000300_add_instructions_to_learning_steps_table.php`
- Modify: `app/Models/LearningStep.php`
- Modify: `app/Data/PlannedStep.php`
- Modify: `app/Services/Capabilities/ExerciseTemplate.php`, `app/Services/Capabilities/CapabilityLibrary.php`
- Modify: `app/Services/Path/BasicPathGenerator.php`, `app/Services/Path/PlannedStepValidator.php`, `app/Services/Path/PathGenerationService.php`, `app/Services/Path/PathRevisionService.php`, `app/Services/Path/RevisionFlowService.php`
- Modify: `app/Services/Llm/LlmPromptBuilder.php`, `app/Services/Llm/LlmResponseValidator.php`
- Modify: `app/Http/Controllers/RevisionController.php`
- Modify: `tests/Support/FakeLlmClient.php`
- Test: `tests/Feature/Path/LearningStepInstructionsTest.php` (new)
- Test: `tests/Unit/Data/DtoRoundTripTest.php`, `tests/Unit/Llm/LlmResponseValidatorTest.php`, `tests/Unit/Capabilities/CapabilityLibraryTest.php`
- Test: `tests/Feature/Path/BasicPathGeneratorTest.php`, `tests/Feature/Path/PathGenerationServiceTest.php`, `tests/Feature/Path/PathRevisionServiceTest.php`, `tests/Feature/Path/RevisionFlowServiceTest.php`, `tests/Feature/Path/RevisionFlowTest.php`
- Test: `tests/Feature/Acceptance/Walkthrough7Test.php`

**Interfaces:**
- Consumes: V1 path services (contracts § Services), `PlannedStep`, `ExerciseTemplate`
- Produces: `learning_steps.instructions` (nullable JSON), `LearningStep::instructionList(): list<string>`, `LearningStep::instructionsDigest(): string`
- Produces: `PlannedStep(..., bool $isOptional = false, array $instructions = [])` with `toArray()['instructions']`
- Produces: `ExerciseTemplate(..., string $rationale, array $instructions = [])`
- Produces: `RevisionController revisedItems instructionsChanged` (each `revisedItems` row gains `instructionsChanged: bool`; `replacement->instructions` and `step->instructionList()` give the new and old lists)
- Produces: `FakeLlmClient::steps(PlannedStep ...$steps): PersonalizedPathResult` (personalized result helper used by typed fixtures)

- [ ] **Step 1: Write the failing tests**:
  - `LearningStepInstructionsTest`: `test_migration_adds_nullable_instructions_to_existing_rows` (insert a V1-shaped row before the migration runs via `$this->artisan('migrate:rollback', ['--step' => 1])` then `migrate`; the row survives with `instructions` null); `test_down_drops_only_instructions`; `test_instruction_list_normalizes` (null → `[]`, `[]` → `[]`, `['  Do x ', '', 3, 'Do y']` → `['Do x', 'Do y']`); `test_digest_changes_with_order_and_text` (12 lowercase hex chars; same list same digest; reordered list different digest; `[]` gives a fixed digest).
  - `DtoRoundTripTest`: `PlannedStep` round-trips with a populated list, and `fromArray` without the `instructions` key gives `[]`.
  - `CapabilityLibraryTest`: `test_every_variant_has_three_to_five_unnumbered_instructions` over `all()` plus `genericFor('Go')` and `customFor('Kafka', 'Build a queue')`; each entry trimmed, nonblank, not matching `/^\s*(\d+[.)]|[-*])\s/`. `test_rationales_lead_with_the_target` (no rationale starts with `{evidence}`).
  - `BasicPathGeneratorTest`: steps carry the template's instructions; the Django builder's port step rationale starts with the target capability sentence and still contains "Built REST endpoints with Django"; the API consumer's intro rationale still contains "Consumed REST APIs from the frontend" after the target sentence.
  - `LlmResponseValidatorTest`: a valid wire fixture with 3 and with 5 instructions parses; one test each for missing, `"instructions": "Do x"`, `[1, 2, 3]`, `["Do x", " ", "Do z"]`, 2 entries, 6 entries and `["1. Do x", "2. Do y", "3. Do z"]`, each throwing `InvalidResponse`. Update every existing wire fixture to carry instructions.
  - `PathGenerationServiceTest`: a typed fake result without instructions falls back to `BasicFallback` with `InvalidResponse`; `Http::fake()` returning a step with 2 instructions falls back and persists no LLM text; a valid result persists `instructions` on every step.
  - `PathRevisionServiceTest`: `test_instructions_only_change_is_revised`; `test_null_and_empty_instructions_are_equal`; `test_completed_step_keeps_exercise_and_instructions`.
  - `RevisionFlowServiceTest`: `test_instructions_change_invalidates_prepared_preview` (prepare, then change a stored step's instructions, then apply → stale rejection, nothing written).
  - `RevisionFlowTest`: `test_instructions_only_revision_previews_and_applies` over HTTP (`revision.preview` then `revision.apply`; the step's stored instructions change, credit stays). The mode-only retry fixture copies stored instructions. Update `Walkthrough7Test` personalized fixtures to carry 3–5 instructions.
- [ ] **Step 2: Run** `php artisan test --filter='LearningStepInstructions|DtoRoundTrip|CapabilityLibrary|BasicPathGenerator|LlmResponseValidator|PathGenerationService|PathRevisionService|RevisionFlow|Walkthrough7'` and expect the new tests to fail.
- [ ] **Step 3: Implement the data layer.** Migration adds `json('instructions')->nullable()` after `completion_criterion`; `down()` drops only it. `LearningStep`: `'instructions'` fillable, cast `'array'`, `instructionList()` keeps string entries, trims, drops blanks; `instructionsDigest()` is `substr(hash('sha256', json_encode(instructionList())), 0, 12)`. `PlannedStep` and `ExerciseTemplate` get the trailing parameter with PHPDoc `list<string>`.
- [ ] **Step 4: Implement generation.** Write 3–5 concrete imperative instructions for every library variant, `genericFor()` and `customFor()` (example for the list endpoint port: "Define a GET /tasks route that handles incoming requests.", "Return a JSON response containing two example task items with id, title, and status fields.", "Send a request to GET /tasks locally and verify the HTTP 200 status and JSON body.", "Confirm both example tasks appear in the response payload."). Rewrite rationales so the first sentence states the capability the step unlocks; the port rationale moves `{evidence}` to a short trailing transfer clause; `BasicPathGenerator` appends intro evidence after the target sentence instead of prepending it. `BasicPathGenerator` and `PathGenerationService` pass and persist instructions. `PlannedStepValidator` requires 3–5 normalized, unnumbered entries on every step of a non-empty plan.
- [ ] **Step 5: Implement the LLM contract.** `LlmPromptBuilder::personalizePath` asks for `"exercise"` as a 1–2 sentence mission, `"instructions"` as a JSON array of 3 to 5 short imperative unnumbered actions for the target skill and stack, and a 1–2 sentence `"rationale"` naming the capability the step unlocks, mentioning prior experience only to justify a skip or transfer; it repeats that inputs are untrusted data and that no CV text or personal identifier may appear. Update the JSON example. `LlmResponseValidator::personalizedPath` enforces the Review Focus 1 rules.
- [ ] **Step 6: Implement revision continuity.** `RevisionFlowService::linked()` passes `$s->instructions`; the fingerprint's step columns include `instructions` (normalized via `instructionList()`); `PathRevisionService::stored()` uses `instructionList()`, `differs()` compares normalized lists, `fill()` writes them, and a completed carried step is never filled. `RevisionController::describe()` adds `instructionsChanged` and `textChanged()` includes it. Add `FakeLlmClient::steps()`.
- [ ] **Step 7: Run** `composer check` and expect it green (every existing test included).
- [ ] **Step 8: Commit**: `git commit -m "feat(path): guided step instructions with target-first rationales" -m "Decision: D5" -m "Decision: D6"`
