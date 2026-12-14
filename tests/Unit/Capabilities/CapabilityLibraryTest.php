<?php

declare(strict_types=1);

namespace Tests\Unit\Capabilities;

use App\Enums\ExerciseVariant;
use App\Enums\SkillLevel;
use App\Services\Capabilities\Capability;
use App\Services\Capabilities\CapabilityLibrary;
use App\Services\Path\PlannedStepValidator;
use OutOfBoundsException;
use PHPUnit\Framework\TestCase;

class CapabilityLibraryTest extends TestCase
{
    private CapabilityLibrary $lib;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lib = new CapabilityLibrary;
    }

    /**
     * @param  list<Capability>  $capabilities
     * @return list<string>
     */
    private function keys(array $capabilities): array
    {
        return array_map(fn (Capability $c) => $c->key, $capabilities);
    }

    public function test_library_holds_the_six_task_api_capabilities_in_order(): void
    {
        $this->assertSame([
            'http:request-basics',
            'laravel:list-endpoint',
            'laravel:create-endpoint',
            'sql:task-storage',
            'auth:restrict-access',
            'testing:feature-tests',
        ], $this->keys($this->lib->all()));
    }

    public function test_get_and_has(): void
    {
        $this->assertTrue($this->lib->has('sql:task-storage'));
        $this->assertFalse($this->lib->has('nope:missing'));
        $this->assertSame('sql:task-storage', $this->lib->get('sql:task-storage')->key);

        $this->expectException(OutOfBoundsException::class);
        $this->lib->get('nope:missing');
    }

    public function test_task_api_outcome_decomposes_with_prerequisites_first(): void
    {
        $keys = $this->keys($this->lib->matchOutcome('Build a Laravel API that lists tasks and accepts a new task.'));

        $this->assertSame(['http:request-basics', 'laravel:list-endpoint', 'laravel:create-endpoint'], $keys);
    }

    public function test_prerequisites_are_added_transitively(): void
    {
        $keys = $this->keys($this->lib->matchOutcome('Add a task'));

        $this->assertSame(['http:request-basics', 'laravel:list-endpoint', 'laravel:create-endpoint'], $keys);
    }

    public function test_in_memory_endpoint_has_no_sql(): void
    {
        $keys = $this->keys($this->lib->matchOutcome('Build an in-memory Laravel endpoint that lists tasks'));

        $this->assertContains('laravel:list-endpoint', $keys);
        $this->assertNotContains('sql:task-storage', $keys);
    }

    public function test_storage_adds_sql_with_reason(): void
    {
        $matched = $this->lib->matchOutcome('Build a Laravel API that stores tasks in a relational database');
        $sql = collect($matched)->firstWhere('key', 'sql:task-storage');

        $this->assertInstanceOf(Capability::class, $sql);
        $this->assertSame('The outcome stores tasks in a relational database and queries them with SQL.', $sql->reason);
        $this->assertSame(['SQL'], $sql->catalogSkillNames);
        $this->assertFalse($sql->essential);
    }

    public function test_sql_practice_writes_the_tasks_it_reads_back(): void
    {
        $practice = $this->lib->get('sql:task-storage')->exercise(ExerciseVariant::Practice);

        $this->assertNotNull($practice);
        $this->assertStringContainsString('insert two tasks', $practice->exercise);
        $this->assertStringContainsString('two inserted tasks', $practice->completionCriterion);
    }

    public function test_exercise_accepts_the_contract_named_argument(): void
    {
        $intro = $this->lib->get('http:request-basics')->exercise(v: ExerciseVariant::Intro);

        $this->assertNotNull($intro);
        $this->assertSame(15, $intro->minutes);
    }

    public function test_adding_authentication(): void
    {
        $keys = $this->keys($this->lib->matchOutcome(
            'Build a Laravel API that lists tasks and accepts a new task, restricted to authenticated users with a token.'
        ));

        $this->assertContains('auth:restrict-access', $keys);
        $this->assertGreaterThan(
            array_search('laravel:list-endpoint', $keys, true),
            array_search('auth:restrict-access', $keys, true),
        );

        $auth = $this->lib->get('auth:restrict-access');
        $this->assertSame(['JWT'], $auth->catalogSkillNames);
        $this->assertSame('Authentication', $auth->customSkillName);
        $this->assertSame(['laravel:list-endpoint'], $auth->prerequisiteKeys);
    }

    public function test_port_exercise_is_verbatim(): void
    {
        $port = $this->lib->get('laravel:list-endpoint')->exercise(ExerciseVariant::Port);

        $this->assertNotNull($port);
        $this->assertSame(ExerciseVariant::Port, $port->variant);
        $this->assertSame('Port a list endpoint you have written before', $port->title);
        $this->assertSame('Create GET /tasks in Laravel.', $port->exercise);
        $this->assertSame('A request returns two example tasks as JSON.', $port->completionCriterion);
        $this->assertSame(20, $port->minutes);
        $this->assertStringContainsString('{evidence}', $port->rationale);
    }

    public function test_list_endpoint_pins_skills_level_and_practice(): void
    {
        $list = $this->lib->get('laravel:list-endpoint');

        $this->assertSame(['Laravel', 'PHP', 'REST API'], $list->catalogSkillNames);
        $this->assertSame(SkillLevel::WorkIndependently, $list->requiredLevel);
        $this->assertTrue($list->essential);
        $this->assertSame(['http:request-basics'], $list->prerequisiteKeys);
        $this->assertNotNull($list->exercise(ExerciseVariant::Practice));
        foreach (['list', 'lists', 'api', 'endpoint', 'get /tasks'] as $keyword) {
            $this->assertContains($keyword, $list->keywords);
        }
    }

    public function test_request_basics_has_intro_and_no_port(): void
    {
        $http = $this->lib->get('http:request-basics');
        $intro = $http->exercise(ExerciseVariant::Intro);

        $this->assertNotNull($intro);
        $this->assertSame('Call a sample endpoint and identify the request method, status and JSON body.', $intro->exercise);
        $this->assertSame(15, $intro->minutes);
        $this->assertNull($http->exercise(ExerciseVariant::Port));
        $this->assertSame(['REST API', 'API'], $http->catalogSkillNames);
        $this->assertSame(SkillLevel::FollowExample, $http->requiredLevel);
        $this->assertFalse($http->essential);
    }

    public function test_create_endpoint_requires_list_endpoint(): void
    {
        $create = $this->lib->get('laravel:create-endpoint');

        $this->assertSame(['laravel:list-endpoint'], $create->prerequisiteKeys);
        foreach (['accepts a new task', 'create', 'post', 'add a task'] as $keyword) {
            $this->assertContains($keyword, $create->keywords);
        }
        $practice = $create->exercise(ExerciseVariant::Practice);
        $this->assertNotNull($practice);
        $this->assertStringContainsString('POST /tasks', $practice->exercise);
        $this->assertStringContainsString('201', $practice->completionCriterion);
    }

    public function test_suggest_outcome_for_laravel(): void
    {
        $this->assertSame(
            'Build a Laravel API that lists tasks and accepts a new task.',
            $this->lib->suggestOutcomeForSkills(['Laravel']),
        );
        $this->assertSame(
            'Build a Laravel API that lists tasks and accepts a new task.',
            $this->lib->suggestOutcomeForSkills(['laravel']),
        );
    }

    public function test_suggest_outcome_unknown_skill_returns_null(): void
    {
        $this->assertNull($this->lib->suggestOutcomeForSkills(['Figma']));
        $this->assertNull($this->lib->suggestOutcomeForSkills([]));
    }

    public function test_every_suggestion_is_a_concrete_outcome(): void
    {
        foreach (['Laravel', 'PHP', 'REST API', 'API', 'SQL', 'JWT', 'Automation Testing'] as $skill) {
            $suggestion = $this->lib->suggestOutcomeForSkills([$skill]);
            $this->assertNotNull($suggestion, $skill);
            $this->assertTrue($this->lib->isConcreteOutcome($suggestion), $suggestion);
        }
    }

    public function test_concrete_outcome_detection(): void
    {
        $this->assertTrue($this->lib->isConcreteOutcome('Build a Laravel API that lists tasks'));
        $this->assertFalse($this->lib->isConcreteOutcome('I want to learn Laravel'));
        $this->assertFalse($this->lib->isConcreteOutcome('Become a backend developer'));
        $this->assertFalse($this->lib->isConcreteOutcome('Build a birdhouse'));
    }

    public function test_generic_and_custom_capabilities(): void
    {
        $generic = $this->lib->genericFor('Docker');
        $this->assertSame('skill:docker', $generic->key);
        $this->assertSame(['Docker'], $generic->catalogSkillNames);
        $this->assertNotNull($generic->exercise(ExerciseVariant::Practice));
        $this->assertNotNull($generic->exercise(ExerciseVariant::Intro));
        $this->assertStringStartsWith('skill:nodejs--', $this->lib->genericFor('Node.js')->key);
        $this->assertSame('skill:nodejs', $this->lib->genericFor('NodeJS')->key);

        $custom = $this->lib->customFor('Htmx', 'Render a task list with htmx');
        $this->assertSame('custom:htmx', $custom->key);
        $this->assertTrue($custom->essential);
        $this->assertSame([], $custom->catalogSkillNames);
        $this->assertSame('Htmx', $custom->customSkillName);
        $this->assertSame([], $custom->prerequisiteKeys);
        $practice = $custom->exercise(ExerciseVariant::Practice);
        $this->assertNotNull($practice);
        $this->assertStringContainsString('Render a task list with htmx', $practice->exercise);
    }

    public function test_plain_names_keep_plain_keys(): void
    {
        $this->assertSame('skill:docker', $this->lib->genericFor('Docker')->key);
        $this->assertSame('skill:automation-testing', $this->lib->genericFor('Automation Testing')->key);
        $this->assertSame('custom:htmx', $this->lib->customFor('Htmx', 'Ship it')->key);
    }

    public function test_keys_ignore_case_and_surrounding_whitespace(): void
    {
        $this->assertSame($this->lib->customFor('Htmx', 'Ship it')->key, $this->lib->customFor('  HTMX ', 'Ship it')->key);
        $this->assertSame($this->lib->genericFor('C++')->key, $this->lib->genericFor('c++')->key);
        $this->assertSame(
            $this->lib->genericFor('Automation Testing')->key,
            $this->lib->genericFor('automation   testing')->key,
        );
    }

    public function test_symbol_skills_get_readable_reversible_keys(): void
    {
        $this->assertSame('skill:c-plus-plus--'.bin2hex('c++'), $this->lib->genericFor('C++')->key);
        $this->assertSame('skill:c-sharp--'.bin2hex('c#'), $this->lib->genericFor('C#')->key);
        $this->assertSame('custom:c--'.bin2hex('c--'), $this->lib->customFor('C--', 'Ship it')->key);
        $this->assertSame('custom:name--'.bin2hex('!!!'), $this->lib->customFor('!!!', 'Ship it')->key);
    }

    public function test_non_plain_keys_decode_to_the_normalized_name(): void
    {
        foreach (['C++', 'Node.js', '  Foo   Bar!  ', 'Café', '.NET Core', 'C--'] as $name) {
            $key = $this->lib->customFor($name, 'Ship it')->key;
            $this->assertMatchesRegularExpression('/--([0-9a-f]+)$/', $key, $name);
            $encoded = substr($key, (int) strrpos($key, '--') + 2);
            $normalized = (string) preg_replace('/\\s+/u', ' ', mb_strtolower(trim($name)));
            $this->assertSame($normalized, hex2bin($encoded), $name);
        }
    }

    public function test_distinct_pending_targets_get_distinct_keys(): void
    {
        $names = ['C', 'C--', 'C-', 'C++', 'C#', 'C+', 'Node.js', 'NodeJS', 'Node js', 'foo-bar', 'foo bar', 'foo_bar', '.NET', 'NET', '!!!', '???'];

        $keys = array_map(fn (string $n) => $this->lib->customFor($n, 'Ship it')->key, $names);

        $this->assertSame($keys, array_values(array_unique($keys)));
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^custom:[a-z0-9]+(-[a-z0-9]+)*(--([0-9a-f]{2})+)?$/', $key);
        }
    }

    public function test_every_catalog_skill_gets_a_distinct_generic_key(): void
    {
        $json = file_get_contents(dirname(__DIR__, 3).'/skills.json');
        $this->assertIsString($json);
        /** @var list<array{name: string}> $skills */
        $skills = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        $keys = array_map(fn (array $s) => $this->lib->genericFor($s['name'])->key, $skills);

        $this->assertCount(100, $keys);
        $this->assertSame($keys, array_values(array_unique($keys)));
    }

    public function test_slug_never_empty(): void
    {
        $this->assertNotSame('skill:', $this->lib->genericFor('!!!')->key);
        $this->assertNotSame('custom:', $this->lib->customFor('!!!', 'Ship it')->key);
    }

    public function test_keyword_matching_is_case_insensitive_and_whole_word(): void
    {
        $this->assertContains('testing:feature-tests', $this->keys($this->lib->matchOutcome('TESTING the API')));
        $this->assertNotContains('testing:feature-tests', $this->keys($this->lib->matchOutcome('Win a contest with tasks')));
        $this->assertNotContains('testing:feature-tests', $this->keys($this->lib->matchOutcome('List all tasks')));
        $this->assertContains('laravel:list-endpoint', $this->keys($this->lib->matchOutcome('Serve GET /TASKS')));
        $this->assertSame([], $this->lib->matchOutcome('Bake bread'));
    }

    public function test_every_capability_has_at_least_one_exercise_and_valid_minutes(): void
    {
        $capabilities = [
            ...$this->lib->all(),
            $this->lib->genericFor('Docker'),
            $this->lib->customFor('Htmx', 'Render a task list with htmx'),
        ];

        foreach ($capabilities as $capability) {
            $this->assertNotEmpty($capability->exercises, $capability->key);
            $this->assertNotNull($capability->exercise(ExerciseVariant::Intro), $capability->key);
            $this->assertNotNull($capability->exercise(ExerciseVariant::Practice), $capability->key);
            foreach ($capability->exercises as $variant => $template) {
                $this->assertSame($variant, $template->variant->value);
                $this->assertGreaterThanOrEqual(5, $template->minutes);
                $this->assertLessThanOrEqual(240, $template->minutes);
                $this->assertNotSame('', $template->title);
                $this->assertNotSame('', $template->exercise);
                $this->assertNotSame('', $template->completionCriterion);
                $this->assertNotSame('', $template->rationale);
            }
            foreach ($capability->prerequisiteKeys as $prerequisite) {
                $this->assertTrue($this->lib->has($prerequisite), $prerequisite);
            }
        }
    }

    public function test_every_variant_has_three_to_five_unnumbered_instructions(): void
    {
        foreach ($this->everyCapability() as $capability) {
            foreach ($capability->exercises as $variant => $template) {
                $where = "{$capability->key} {$variant}";
                $this->assertTrue(array_is_list($template->instructions), $where);
                $this->assertGreaterThanOrEqual(3, count($template->instructions), $where);
                $this->assertLessThanOrEqual(5, count($template->instructions), $where);
                $this->assertTrue(PlannedStepValidator::instructionsAreValid($template->instructions), $where);
                foreach ($template->instructions as $instruction) {
                    $this->assertIsString($instruction, $where);
                    $this->assertSame(trim($instruction), $instruction, $where);
                    $this->assertNotSame('', $instruction, $where);
                    $this->assertDoesNotMatchRegularExpression('/^\s*(\d+[.)]|[-*])\s/', $instruction, $where);
                }
            }
        }
    }

    public function test_rationales_lead_with_the_target(): void
    {
        foreach ($this->everyCapability() as $capability) {
            foreach ($capability->exercises as $variant => $template) {
                $this->assertStringStartsNotWith('{evidence}', $template->rationale, "{$capability->key} {$variant}");
            }
        }
    }

    public function test_port_rationale_names_the_target_before_the_evidence(): void
    {
        $port = $this->lib->get('laravel:list-endpoint')->exercise(ExerciseVariant::Port);

        $this->assertNotNull($port);
        $this->assertNotFalse(strpos($port->rationale, '{skill}'));
        $this->assertGreaterThan(strpos($port->rationale, '{skill}'), strpos($port->rationale, '{evidence}'));
    }

    /**
     * @return list<Capability>
     */
    private function everyCapability(): array
    {
        return [
            ...$this->lib->all(),
            $this->lib->genericFor('Go'),
            $this->lib->customFor('Kafka', 'Build a queue'),
        ];
    }

    public function test_outcome_concept_skills_maps_platform_iac_and_cicd_concepts_to_catalog_names(): void
    {
        $library = new CapabilityLibrary;

        $outcome = 'Build and document a small platform that deploys a containerized application using infrastructure as code and a basic CI/CD pipeline. I want to be able to work as a Forward Deployed Engineer and a Platforms Engineer.';

        $skills = $library->outcomeConceptSkills($outcome);

        $this->assertSame(['Docker', 'Terraform', 'GitHub Actions', 'DevOps'], $skills);
        $this->assertSame([], $library->outcomeConceptSkills('Build a homepage that greets visitors.'));
    }

    public function test_outcome_skill_for_keeps_generic_key_with_outcome_reason(): void
    {
        $library = new CapabilityLibrary;

        $capability = $library->outcomeSkillFor('Docker');

        $this->assertSame('skill:docker', $capability->key);
        $this->assertSame(['Docker'], $capability->catalogSkillNames);
        $this->assertSame('The stated outcome calls for Docker.', $capability->reason);
        $this->assertFalse($capability->essential);
    }

    public function test_outcome_fallback_for_returns_deterministic_outcome_keyed_capability(): void
    {
        $library = new CapabilityLibrary;

        $first = $library->outcomeFallbackFor('Build a WebAssembly audio synthesizer that plays a sine wave.');
        $sameWhitespace = $library->outcomeFallbackFor("  Build   a WebAssembly audio synthesizer that plays a sine wave.\n");
        $different = $library->outcomeFallbackFor('Build a WebAssembly MIDI sequencer that exports WAV files.');

        $this->assertStringStartsWith('outcome:', $first->key);
        $this->assertSame($first->key, $sameWhitespace->key);
        $this->assertNotSame($first->key, $different->key);
        $this->assertSame('Outcome milestone', $first->customSkillName);
        $this->assertTrue($first->essential);
        $this->assertNotNull($first->exercise(ExerciseVariant::Practice));
    }
}
