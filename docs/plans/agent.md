# AGENT: OpenAI-compatible LLM client Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Read `docs/plans/00-contracts.md` and `docs/decisions.md` first.

**Goal:** The real `LlmClientInterface` implementation. It calls any OpenAI-compatible chat completions endpoint, retries transient failures, validates every response strictly into the contract DTOs, and turns every failure into `LlmUnavailableException`.

**Architecture:** One client class, one prompt builder per method, one validator per result DTO. Bound in `LlmServiceProvider`. Configured only through `config/llm.php`, which already exists.

**Tech Stack:** Laravel HTTP client (`Http::timeout()->retry()`), `Http::fake()` in tests.

**Spec:** `docs/engineering-spec.md` §3.4, decision D16.

## Global Constraints

See `docs/plans/00-contracts.md` § Global Constraints. The API key is read from config only, never logged, never put in an exception message.

## Review Focus

Review Focus item 3 (plausible but wrong LLM output) is tested here.

---

### Task 1: OpenAiCompatibleLlmClient with retry and strict validation

**Files:**
- Create: `app/Services/Llm/OpenAiCompatibleLlmClient.php`, `app/Services/Llm/LlmPromptBuilder.php`, `app/Services/Llm/LlmResponseValidator.php`
- Modify: `app/Providers/LlmServiceProvider.php`
- Test: `tests/Feature/Llm/OpenAiCompatibleLlmClientTest.php`, `tests/Unit/Llm/LlmResponseValidatorTest.php`

**Interfaces:**
- Consumes: BASE Task 2 (`LlmClientInterface`, `LlmUnavailableException`, `LlmOutageSwitch`, `CvExtractionResult`, `GoalInterpretationResult`, `PersonalizedPathResult`, `LlmFailureReason`)
- Produces: `OpenAiCompatibleLlmClient`, `LlmResponseValidator::cvExtraction`, `LlmResponseValidator::goalInterpretation`, `LlmResponseValidator::personalizedPath`

- [ ] **Step 1: Write the failing tests** (`Http::fake()`, with `config(['llm.enabled' => true, 'llm.api_key' => 'test-key', 'llm.base_url' => 'https://llm.test/v1'])`):
  - `test_disabled_config_throws_disabled_without_http`: with `llm.enabled` false, the call throws reason `Disabled` and `Http::assertNothingSent()` holds.
  - `test_forced_outage_throws_without_http`: with `LlmOutageSwitch::setForced(true)`, the call throws `ForcedOutage` and nothing is sent.
  - `test_interpret_goal_success`: a fake 200 whose `choices[0].message.content` is valid JSON gives a `GoalInterpretationResult` with mode `Llm`. The request went to `https://llm.test/v1/chat/completions` with a bearer token, `model` from config and `response_format` `json_object`.
  - `test_retries_429_and_5xx_then_succeeds`: the sequence 429, 503, 200 succeeds, with 3 requests sent.
  - `test_persistent_500_throws_transport`, `test_connection_exception_throws_transport`.
  - `test_malformed_json_throws_invalid_response`, `test_json_wrapped_in_prose_throws_invalid_response`.
  - `test_unknown_catalog_id_throws_invalid_response`: an interpretation with a target skill id that is not in `$catalogSkills`.
  - `test_path_step_with_unknown_outcome_key_throws_invalid_response`: a step whose `outcome_key` is not in `GapReport::keys()`.
  - `test_path_step_minutes_out_of_range_throws_invalid_response`: 0 and 241.
  - `test_empty_required_field_throws_invalid_response`: an empty title or criterion.
  - `test_api_key_never_in_exception_message`.
- [ ] **Step 2: Run** `php artisan test --filter='OpenAiCompatibleLlmClientTest|LlmResponseValidatorTest'` and expect it to fail.
- [ ] **Step 3: Implement**:
  - `OpenAiCompatibleLlmClient(LlmOutageSwitch $switch, LlmPromptBuilder $prompts, LlmResponseValidator $validator)`. Each method checks enabled, then the outage switch, then sends `Http::baseUrl(config('llm.base_url'))->withToken(config('llm.api_key'))->timeout(config('llm.timeout_seconds'))->retry(config('llm.max_retries') + 1, 200, fn ($e) => transient($e), throw: false)`. Transient means a `ConnectionException`, 429 or 5xx. The client then decodes `choices.0.message.content` with `json_decode(..., flags: JSON_THROW_ON_ERROR)`.
  - `LlmPromptBuilder` creates a system plus user message pair per method. The JSON shape it asks for is exactly the DTO's `toArray()` shape. Each message names the catalog skills as `id: name`.
  - `LlmResponseValidator` checks required keys, types, enum values, ids against the catalog list, outcome keys against `GapReport::keys()` and minutes 1–240. The CV result gets `usedFallback=false`, the interpretation result gets `mode=Llm`, the path result gets `mode=Personalized`. Any violation throws `InvalidResponse`.
  - In the provider, bind `LlmClientInterface` to `OpenAiCompatibleLlmClient`. The `Disabled` default now comes from config.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(llm): OpenAI-compatible client with retry and strict validation" -m "Decision: D5"`
