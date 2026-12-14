# CAP: Capability library Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:test-driven-development. Read `docs/plans/00-contracts.md` and `docs/decisions.md` (D12) first.

**Goal:** The curated, typed knowledge that lets the product decompose an outcome into requirements and pick experience-aware exercises without an LLM.

**Architecture:** Pure PHP with no database: readonly value objects plus a registry class. The catalog link is by skill name, and GAP resolves names to ids.

**Tech Stack:** PHP 8.3 readonly classes, PHPUnit unit tests.

**Spec:** `docs/product-spec.md` §2–§4, `docs/engineering-spec.md` §3.3.

## Global Constraints

See `docs/plans/00-contracts.md` § Global Constraints and § Capability library. The pinned strings there are verbatim.

## Review Focus

Not applicable here: there is no user input. The keyword matching edge cases are in Step 1.

---

### Task 1: CapabilityLibrary with the task API capabilities

**Files:**
- Create: `app/Services/Capabilities/ExerciseTemplate.php`, `app/Services/Capabilities/Capability.php`, `app/Services/Capabilities/CapabilityLibrary.php`
- Test: `tests/Unit/Capabilities/CapabilityLibraryTest.php`

**Interfaces:**
- Consumes: BASE Task 2 (`SkillLevel`, `ExerciseVariant`)
- Produces: `ExerciseTemplate`, `Capability`, `CapabilityLibrary::matchOutcome`, `CapabilityLibrary::suggestOutcomeForSkills`, `CapabilityLibrary::genericFor`, `CapabilityLibrary::customFor`, `CapabilityLibrary::isConcreteOutcome`, `CapabilityLibrary::get`, the capability keys `http:request-basics`, `laravel:list-endpoint`, `laravel:create-endpoint`, `sql:task-storage`, `auth:restrict-access`, `testing:feature-tests`

- [ ] **Step 1: Write the failing tests**:

```php
public function test_task_api_outcome_decomposes_with_prerequisites_first(): void
{
    $keys = array_map(fn ($c) => $c->key, $this->lib->matchOutcome('Build a Laravel API that lists tasks and accepts a new task.'));
    $this->assertSame(['http:request-basics', 'laravel:list-endpoint', 'laravel:create-endpoint'], $keys);
}
public function test_in_memory_endpoint_has_no_sql(): void
{
    $keys = array_map(fn ($c) => $c->key, $this->lib->matchOutcome('Build an in-memory Laravel endpoint that lists tasks'));
    $this->assertNotContains('sql:task-storage', $keys);
}
public function test_storage_adds_sql_with_reason(): void
{
    $sql = collect($this->lib->matchOutcome('Build a Laravel API that stores tasks in a relational database'))->firstWhere('key', 'sql:task-storage');
    $this->assertSame('The outcome stores tasks in a relational database and queries them with SQL.', $sql->reason);
}
public function test_adding_authentication(): void   // 'auth:restrict-access' appears after 'laravel:list-endpoint'
public function test_port_exercise_is_verbatim(): void
{
    $port = $this->lib->get('laravel:list-endpoint')->exercise(ExerciseVariant::Port);
    $this->assertSame('Create GET /tasks in Laravel.', $port->exercise);
    $this->assertSame('A request returns two example tasks as JSON.', $port->completionCriterion);
    $this->assertSame(20, $port->minutes);
}
public function test_request_basics_has_intro_and_no_port(): void
public function test_suggest_outcome_for_laravel(): void   // exact contract sentence
public function test_suggest_outcome_unknown_skill_returns_null(): void   // ['Figma']
public function test_concrete_outcome_detection(): void
// true: 'Build a Laravel API that lists tasks'; false: 'I want to learn Laravel'; false: 'Become a backend developer'
public function test_generic_and_custom_capabilities(): void
// genericFor('Docker')->key === 'skill:docker' with a practice exercise;
// customFor('Htmx', 'Render a task list with htmx')->key === 'custom:htmx', essential, catalogSkillNames === []
public function test_keyword_matching_is_case_insensitive_and_whole_word(): void
// 'TESTING the API' matches testing:feature-tests; 'contest' does not match 'test'
public function test_every_capability_has_at_least_one_exercise_and_valid_minutes(): void   // 5..240
```

- [ ] **Step 2: Run** `php artisan test --filter=CapabilityLibraryTest` and expect it to fail.
- [ ] **Step 3: Implement** the three classes. `CapabilityLibrary` holds the six capabilities as a private const-like builder method. Every capability has intro and practice exercises, plus port where the contract says so. Rationale texts reference `{evidence}` so PATH can say why ("You built REST endpoints with Django, so this ports that experience to Laravel."). `matchOutcome` adds prerequisites transitively, then orders them topologically by prerequisites, with ties in library order.
- [ ] **Step 4: Run** `composer check` and expect it green.
- [ ] **Step 5: Commit**: `git commit -m "feat(capabilities): curated capability library for deterministic gaps and exercises" -m "Decision: D4"`
