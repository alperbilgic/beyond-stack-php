<?php

declare(strict_types=1);

namespace App\Services\Capabilities;

use App\Enums\ExerciseVariant;
use App\Enums\SkillLevel;
use Illuminate\Support\Str;
use LogicException;
use OutOfBoundsException;

/**
 * Curated, typed domain knowledge (decision D12): decomposes an outcome into
 * capabilities and supplies experience-aware exercises without an LLM.
 */
final class CapabilityLibrary
{
    private const TASK_API_OUTCOME = 'Build a Laravel API that lists tasks and accepts a new task.';

    /**
     * Suggested outcome per lower-case catalog skill name.
     */
    private const SUGGESTIONS = [
        'laravel' => self::TASK_API_OUTCOME,
        'php' => self::TASK_API_OUTCOME,
        'rest api' => self::TASK_API_OUTCOME,
        'api' => self::TASK_API_OUTCOME,
        'sql' => 'Build a Laravel API that stores tasks in a relational database and lists them.',
        'jwt' => 'Build a Laravel API that lists tasks and restricts access with authentication.',
        'automation testing' => 'Write feature tests for a Laravel API that lists tasks and accepts a new task.',
    ];

    /**
     * Verbs that make an outcome something the learner can build and demonstrate.
     */
    private const BUILD_VERBS = ['build', 'create', 'implement', 'write', 'ship', 'make', 'develop'];

    /**
     * Domain-concept keywords in a non-curated outcome mapped to exact catalog
     * skill names. Kept out of SkillMatcher::ALIASES so CV extraction never
     * infers skills from generic prose words such as "platform" or "container".
     *
     * @var array<string, list<string>>
     */
    private const OUTCOME_CONCEPT_SKILLS = [
        'Docker' => ['container', 'containers', 'containerized', 'containerised', 'containerize', 'containerise', 'dockerfile'],
        'Terraform' => ['infrastructure as code', 'iac', 'terraform'],
        'GitHub Actions' => ['ci/cd', 'ci cd', 'cicd', 'continuous integration', 'continuous delivery', 'continuous deployment', 'pipeline', 'pipelines'],
        'DevOps' => ['platform engineer', 'platforms engineer', 'platform engineering', 'devops', 'sre', 'site reliability'],
        'Kubernetes' => ['kubernetes', 'k8s', 'orchestration', 'helm', 'cluster'],
        'Linux' => ['linux', 'bash', 'shell scripting'],
        'AWS' => ['aws', 'amazon web services', 'cloud infrastructure'],
        'PostgreSQL' => ['postgres', 'postgresql'],
        'REST API' => ['web service', 'web services', 'microservice', 'microservices'],
    ];

    /** @var array<string, Capability>|null */
    private ?array $capabilities = null;

    /**
     * @return list<Capability>
     */
    public function all(): array
    {
        return array_values($this->capabilities());
    }

    public function has(string $key): bool
    {
        return isset($this->capabilities()[$key]);
    }

    public function get(string $key): Capability
    {
        return $this->capabilities()[$key]
            ?? throw new OutOfBoundsException("Unknown capability [{$key}].");
    }

    /**
     * Keyword-matched capabilities plus their transitive prerequisites,
     * prerequisites first, ties in library order.
     *
     * @return list<Capability>
     */
    public function matchOutcome(string $outcome): array
    {
        $selected = [];
        foreach ($this->capabilities() as $key => $capability) {
            if ($this->mentionsAny($outcome, $capability->keywords)) {
                $this->addWithPrerequisites($key, $selected);
            }
        }

        return $this->orderByPrerequisites($selected);
    }

    /**
     * @param  list<string>  $skillNames
     */
    public function suggestOutcomeForSkills(array $skillNames): ?string
    {
        foreach ($skillNames as $name) {
            $suggestion = self::SUGGESTIONS[mb_strtolower(trim($name))] ?? null;
            if ($suggestion !== null) {
                return $suggestion;
            }
        }

        return null;
    }

    public function isConcreteOutcome(string $text): bool
    {
        return $this->mentionsAny($text, self::BUILD_VERBS)
            && $this->matchOutcome($text) !== [];
    }

    /**
     * A capability for a catalog skill that no curated capability covers.
     */
    public function genericFor(string $skillLabel): Capability
    {
        $label = trim($skillLabel);

        return new Capability(
            key: 'skill:'.$this->slug($label),
            title: "Practise {$label}",
            keywords: [],
            catalogSkillNames: [$label],
            customSkillName: null,
            requiredLevel: SkillLevel::WorkIndependently,
            reason: "The goal names {$label} as a skill to learn.",
            essential: false,
            prerequisiteKeys: [],
            exercises: self::exercises(
                new ExerciseTemplate(
                    ExerciseVariant::Intro,
                    "Get started with {$label}",
                    "Follow an introductory {$label} tutorial and reproduce its first worked example.",
                    'The worked example runs on your machine and you can explain each step.',
                    30,
                    'This step unlocks a first working {skill} example, built by following a guided tutorial.',
                    [
                        "Find an introductory {$label} tutorial in the official documentation.",
                        "Set up {$label} on your machine as the tutorial describes.",
                        'Reproduce the first worked example of the tutorial.',
                        'Run the example and write one line on what each part of it does.',
                    ],
                ),
                new ExerciseTemplate(
                    ExerciseVariant::Practice,
                    "Use {$label} on a small task",
                    "Use {$label} for one small piece of your own project without following a tutorial step by step.",
                    'You can show the result working and explain one choice you made.',
                    45,
                    'This step unlocks using {skill} on your own, which the goal requires.',
                    [
                        "Pick one small piece of your own project that {$label} can handle.",
                        "Build that piece with {$label} without following a tutorial step by step.",
                        'Run it and check that the result works.',
                        'Write down one choice you made and why.',
                    ],
                ),
            ),
        );
    }

    /**
     * A capability for an unlisted skill: its exercises are based on the
     * learner's stated outcome because it has no catalog relationships.
     */
    public function customFor(string $name, string $outcome): Capability
    {
        $name = trim($name);
        $goal = rtrim(trim($outcome), '. ');
        if ($goal === '') {
            $goal = "Use {$name} for your stated outcome";
        }

        return new Capability(
            key: 'custom:'.$this->slug($name),
            title: $name,
            keywords: [],
            catalogSkillNames: [],
            customSkillName: $name,
            requiredLevel: SkillLevel::WorkIndependently,
            reason: "The stated outcome needs {$name}.",
            essential: true,
            prerequisiteKeys: [],
            exercises: self::exercises(
                new ExerciseTemplate(
                    ExerciseVariant::Intro,
                    "Explore {$name} for your outcome",
                    "Follow an introductory {$name} example and note which part of it serves this outcome: {$goal}.",
                    'You can run the example and name the part of it your outcome needs.',
                    30,
                    'This step unlocks the part of {skill} your stated outcome needs. {skill} has no catalog relationships yet, so the exercise starts from your outcome.',
                    [
                        "Find an introductory {$name} example in its official documentation.",
                        'Run the example on your machine.',
                        'Name the part of the example that your stated outcome needs.',
                    ],
                ),
                new ExerciseTemplate(
                    ExerciseVariant::Practice,
                    "Take the first step with {$name}",
                    "Build the first working piece of this outcome with {$name}: {$goal}.",
                    'You can show the first piece of the outcome working.',
                    45,
                    'This step unlocks the first working piece of your outcome with {skill}. {skill} has no catalog relationships yet, so the exercise is based on your stated outcome.',
                    [
                        "Choose the smallest piece of your stated outcome that {$name} can deliver.",
                        "Build that piece with {$name}.",
                        'Run it and check that it works as your outcome describes.',
                    ],
                ),
            ),
        );
    }

    /**
     * Exact catalog skill names implied by domain concepts in an outcome that
     * did not match the curated capability set.
     *
     * @return list<string>
     */
    public function outcomeConceptSkills(string $outcome): array
    {
        if (trim($outcome) === '') {
            return [];
        }

        $matched = [];
        foreach (self::OUTCOME_CONCEPT_SKILLS as $skillName => $keywords) {
            if ($this->mentionsAny($outcome, $keywords)) {
                $matched[] = $skillName;
            }
        }

        return $matched;
    }

    /**
     * A generic capability for a catalog skill inferred from the stated outcome.
     */
    public function outcomeSkillFor(string $skillLabel): Capability
    {
        $label = trim($skillLabel);
        $generic = $this->genericFor($label);

        return new Capability(
            key: $generic->key,
            title: $generic->title,
            keywords: $generic->keywords,
            catalogSkillNames: $generic->catalogSkillNames,
            customSkillName: $generic->customSkillName,
            requiredLevel: $generic->requiredLevel,
            reason: "The stated outcome calls for {$label}.",
            essential: false,
            prerequisiteKeys: $generic->prerequisiteKeys,
            exercises: $generic->exercises,
        );
    }

    /**
     * Deterministic fallback capability for a non-empty outcome that matches no
     * curated capability, catalog skill or target requirement.
     */
    public function outcomeFallbackFor(string $outcome): Capability
    {
        $normalized = mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($outcome)));
        $custom = $this->customFor('Outcome milestone', $outcome);

        return new Capability(
            key: 'outcome:'.substr(hash('sha256', $normalized), 0, 12),
            title: $custom->title,
            keywords: [],
            catalogSkillNames: [],
            customSkillName: $custom->customSkillName,
            requiredLevel: $custom->requiredLevel,
            reason: 'The stated outcome needs hands-on practice to build and demonstrate it.',
            essential: true,
            prerequisiteKeys: [],
            exercises: $custom->exercises,
        );
    }

    /**
     * @return array<string, Capability>
     */
    private function capabilities(): array
    {
        if ($this->capabilities === null) {
            $this->capabilities = [];
            foreach ($this->build() as $capability) {
                $this->capabilities[$capability->key] = $capability;
            }
        }

        return $this->capabilities;
    }

    /**
     * The curated task API capabilities, in library order.
     *
     * @return list<Capability>
     */
    private function build(): array
    {
        return [
            new Capability(
                key: 'http:request-basics',
                title: 'HTTP requests and responses',
                keywords: ['http', 'request', 'requests', 'response', 'responses', 'rest'],
                catalogSkillNames: ['REST API', 'API'],
                customSkillName: null,
                requiredLevel: SkillLevel::FollowExample,
                reason: 'The outcome serves HTTP requests and answers them with JSON responses.',
                essential: false,
                prerequisiteKeys: [],
                exercises: self::exercises(
                    new ExerciseTemplate(
                        ExerciseVariant::Intro,
                        'Read a request and its response',
                        'Call a sample endpoint and identify the request method, status and JSON body.',
                        'You can name the method, the status code and the JSON fields of one response.',
                        15,
                        'This step unlocks reading an HTTP request and its JSON response, the exchange every route you build will produce.',
                        [
                            'Pick a sample API endpoint that returns JSON.',
                            'Send a GET request to it with your browser, curl or an HTTP client.',
                            'Note the request method and the response status code.',
                            'List the top-level fields of the JSON body.',
                        ],
                    ),
                    new ExerciseTemplate(
                        ExerciseVariant::Practice,
                        'Compare a GET and a POST request',
                        'Send a GET and a POST request to a sample API and compare their methods, statuses and JSON bodies.',
                        'You can explain why the two responses differ in status and body.',
                        20,
                        'This step unlocks telling {skill} requests apart by method, status and body before you write your own.',
                        [
                            'Send a GET request to a sample API and keep its response.',
                            'Send a POST request with a small JSON body to the same API.',
                            'Compare the methods, status codes and JSON bodies of the two responses.',
                            'Write one sentence on why the two statuses differ.',
                        ],
                    ),
                ),
            ),
            new Capability(
                key: 'laravel:list-endpoint',
                title: 'List endpoint in Laravel',
                keywords: ['list', 'lists', 'api', 'endpoint', 'endpoints', 'get /tasks'],
                catalogSkillNames: ['Laravel', 'PHP', 'REST API'],
                customSkillName: null,
                requiredLevel: SkillLevel::WorkIndependently,
                reason: 'The outcome lists tasks, so the learner defines a Laravel route that returns JSON on their own.',
                essential: true,
                prerequisiteKeys: ['http:request-basics'],
                exercises: self::exercises(
                    new ExerciseTemplate(
                        ExerciseVariant::Intro,
                        'Follow a worked list endpoint',
                        'Follow a worked example that defines GET /tasks in Laravel and returns a fixed array as JSON.',
                        'A request to GET /tasks returns the example array as JSON.',
                        20,
                        'This step unlocks mapping a {skill} route to a JSON response by following a worked example.',
                        [
                            'Open the routes file of a Laravel project.',
                            'Add the worked example GET /tasks route that returns a fixed array.',
                            'Start the local server with php artisan serve.',
                            'Request GET /tasks and compare the JSON with the example array.',
                        ],
                    ),
                    new ExerciseTemplate(
                        ExerciseVariant::Port,
                        'Port a list endpoint you have written before',
                        'Create GET /tasks in Laravel.',
                        'A request returns two example tasks as JSON.',
                        20,
                        'This step unlocks returning JSON from a {skill} route you write yourself. It ports what you have done before: {evidence}.',
                        [
                            'Define a GET /tasks route that handles incoming requests.',
                            'Return a JSON response containing two example task items with id, title, and status fields.',
                            'Send a request to GET /tasks locally and verify the HTTP 200 status and JSON body.',
                            'Confirm both example tasks appear in the response payload.',
                        ],
                    ),
                    new ExerciseTemplate(
                        ExerciseVariant::Practice,
                        'Build your first list endpoint',
                        'Define GET /tasks in Laravel yourself and return two example tasks as JSON from a controller.',
                        'A request returns two example tasks as JSON.',
                        30,
                        'This step unlocks defining a {skill} route that returns JSON on your own, the first endpoint the outcome needs.',
                        [
                            'Create a TaskController with an index method.',
                            'Define a GET /tasks route that points to the index method.',
                            'Return two example tasks with id, title and status fields as JSON.',
                            'Request GET /tasks locally and check the 200 status and both tasks in the body.',
                        ],
                    ),
                ),
            ),
            new Capability(
                key: 'laravel:create-endpoint',
                title: 'Create endpoint in Laravel',
                keywords: ['accepts a new task', 'create', 'post', 'add a task'],
                catalogSkillNames: ['Laravel', 'PHP', 'REST API'],
                customSkillName: null,
                requiredLevel: SkillLevel::WorkIndependently,
                reason: 'The outcome accepts a new task, so POST /tasks validates the input and returns 201.',
                essential: true,
                prerequisiteKeys: ['laravel:list-endpoint'],
                exercises: self::exercises(
                    new ExerciseTemplate(
                        ExerciseVariant::Intro,
                        'Follow a worked create endpoint',
                        'Follow a worked example that validates a POST /tasks request in Laravel and returns the new task.',
                        'A valid POST /tasks request returns 201 with the new task as JSON.',
                        25,
                        'This step unlocks validating input in {skill} by following a worked create endpoint.',
                        [
                            'Add the worked example POST /tasks route and its controller method.',
                            'Read how the request is validated before the task is built.',
                            'Send a valid POST /tasks request and check the 201 status and JSON body.',
                            'Send a request without a title and note the validation error.',
                        ],
                    ),
                    new ExerciseTemplate(
                        ExerciseVariant::Practice,
                        'Accept a new task',
                        'Create POST /tasks in Laravel that validates the title and returns the new task.',
                        'A valid request returns 201 with the task as JSON, and a request without a title returns 422.',
                        30,
                        'This step unlocks accepting new tasks through {skill}, building on your list endpoint.',
                        [
                            'Add a store method to your TaskController.',
                            'Define a POST /tasks route that points to the store method.',
                            'Validate that the request has a title and return the new task with status 201.',
                            'Send one request with a title and one without, and check for 201 and 422.',
                        ],
                    ),
                ),
            ),
            new Capability(
                key: 'sql:task-storage',
                title: 'Store tasks with SQL',
                keywords: ['database', 'store', 'stores', 'persist', 'sql', 'relational', 'sqlite', 'mysql', 'postgres'],
                catalogSkillNames: ['SQL'],
                customSkillName: null,
                requiredLevel: SkillLevel::WorkIndependently,
                reason: 'The outcome stores tasks in a relational database and queries them with SQL.',
                essential: false,
                prerequisiteKeys: [],
                exercises: self::exercises(
                    new ExerciseTemplate(
                        ExerciseVariant::Intro,
                        'Follow a worked tasks table',
                        'Follow a worked example that creates a tasks table with a migration and reads it with a query.',
                        'The migration runs and the query returns the rows you inserted.',
                        25,
                        'This step unlocks storing and reading tasks with {skill} by following a worked example.',
                        [
                            'Add the worked example migration that creates a tasks table.',
                            'Run php artisan migrate against a SQLite database.',
                            'Insert two rows into the tasks table.',
                            'Run the example query and check that it returns both rows.',
                        ],
                    ),
                    new ExerciseTemplate(
                        ExerciseVariant::Practice,
                        'Store tasks in the database',
                        'Create a tasks table in SQLite with a migration, insert two tasks, and return them from GET /tasks with a query.',
                        'GET /tasks returns the two inserted tasks from the database, and they are still listed after the server restarts.',
                        40,
                        'This step unlocks keeping tasks between requests with {skill} storage and queries.',
                        [
                            'Create a migration for a tasks table with title and status columns and run it on SQLite.',
                            'Insert two tasks into the table.',
                            'Change GET /tasks to read the tasks with a query.',
                            'Restart the server and check that GET /tasks still lists both tasks.',
                        ],
                    ),
                ),
            ),
            new Capability(
                key: 'auth:restrict-access',
                title: 'Restrict access with authentication',
                keywords: ['authentication', 'authenticated', 'auth', 'login', 'restrict', 'token', 'jwt'],
                catalogSkillNames: ['JWT'],
                customSkillName: 'Authentication',
                requiredLevel: SkillLevel::WorkIndependently,
                reason: 'The outcome restricts the task endpoints to authenticated requests.',
                essential: true,
                prerequisiteKeys: ['laravel:list-endpoint'],
                exercises: self::exercises(
                    new ExerciseTemplate(
                        ExerciseVariant::Intro,
                        'Follow a worked token check',
                        'Follow a worked example that protects GET /tasks in Laravel with a token check.',
                        'A request without a token gets 401 and a request with the example token gets the tasks.',
                        25,
                        'This step unlocks guarding a route with {skill} by following a worked token check.',
                        [
                            'Add the worked example token check to GET /tasks.',
                            'Request GET /tasks without a token and check for 401.',
                            'Request GET /tasks with the example token and check that the tasks come back.',
                        ],
                    ),
                    new ExerciseTemplate(
                        ExerciseVariant::Practice,
                        'Restrict the task endpoints',
                        'Restrict the task endpoints to authenticated requests with a token.',
                        'A request without a valid token gets 401, and a request with one gets the tasks.',
                        35,
                        'This step unlocks restricting who can use your task endpoints with {skill}.',
                        [
                            'Store one valid token in a config value or a tokens table.',
                            'Add middleware that answers requests without a valid token with 401.',
                            'Apply the middleware to the task endpoints.',
                            'Send requests with and without the token and check for the tasks and for 401.',
                        ],
                    ),
                ),
            ),
            new Capability(
                key: 'testing:feature-tests',
                title: 'Feature tests for the API',
                keywords: ['test', 'tests', 'testing', 'automated testing'],
                catalogSkillNames: ['Automation Testing'],
                customSkillName: null,
                requiredLevel: SkillLevel::WorkIndependently,
                reason: 'The outcome includes automated tests that prove the endpoints work.',
                essential: true,
                prerequisiteKeys: [],
                exercises: self::exercises(
                    new ExerciseTemplate(
                        ExerciseVariant::Intro,
                        'Follow a worked feature test',
                        'Follow a worked example of a Laravel feature test that calls an endpoint and asserts its JSON.',
                        'The example test passes with php artisan test.',
                        20,
                        'This step unlocks exercising an endpoint end to end with {skill} by following a worked feature test.',
                        [
                            'Add the worked example feature test to tests/Feature.',
                            'Read how it calls the endpoint and asserts the JSON.',
                            'Run php artisan test and check that the example passes.',
                        ],
                    ),
                    new ExerciseTemplate(
                        ExerciseVariant::Practice,
                        'Test your task endpoints',
                        'Write a feature test that calls GET /tasks and asserts status 200 and two tasks in the JSON.',
                        'The test passes, and it fails when you break the endpoint.',
                        30,
                        'This step unlocks proving that your task endpoints work with {skill}.',
                        [
                            'Create a feature test class for the task endpoints.',
                            'Call GET /tasks and assert status 200.',
                            'Assert that the JSON holds two tasks.',
                            'Break the endpoint on purpose and see the test fail with php artisan test.',
                            'Restore the endpoint and run the test green again.',
                        ],
                    ),
                ),
            ),
        ];
    }

    /**
     * @return array<string, ExerciseTemplate>
     */
    private static function exercises(ExerciseTemplate ...$templates): array
    {
        $byVariant = [];
        foreach ($templates as $template) {
            $byVariant[$template->variant->value] = $template;
        }

        return $byVariant;
    }

    /**
     * @param  list<string>  $words
     */
    private function mentionsAny(string $text, array $words): bool
    {
        foreach ($words as $word) {
            $pattern = '/(?<![\p{L}\p{N}_])'.preg_quote($word, '/').'(?![\p{L}\p{N}_])/iu';
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, true>  $selected
     */
    private function addWithPrerequisites(string $key, array &$selected): void
    {
        if (isset($selected[$key])) {
            return;
        }
        $selected[$key] = true;
        foreach ($this->get($key)->prerequisiteKeys as $prerequisite) {
            $this->addWithPrerequisites($prerequisite, $selected);
        }
    }

    /**
     * Kahn's algorithm, always taking the first ready capability in library order.
     *
     * @param  array<string, true>  $selected
     * @return list<Capability>
     */
    private function orderByPrerequisites(array $selected): array
    {
        $ordered = [];
        $emitted = [];
        while (count($ordered) < count($selected)) {
            $next = null;
            foreach ($this->capabilities() as $key => $capability) {
                if (! isset($selected[$key]) || isset($emitted[$key])) {
                    continue;
                }
                $pending = array_filter($capability->prerequisiteKeys, fn (string $p): bool => ! isset($emitted[$p]));
                if ($pending === []) {
                    $next = $capability;
                    break;
                }
            }
            if ($next === null) {
                throw new LogicException('Capability prerequisites contain a cycle.');
            }
            $emitted[$next->key] = true;
            $ordered[] = $next;
        }

        return $ordered;
    }

    /**
     * The one slug rule for skill-backed and custom outcome keys. Names that
     * differ only in case or whitespace share a key; any other difference
     * gives a different key.
     *
     * The normalized name is the name lowercased and trimmed, with whitespace
     * runs collapsed to one space. A plain normalized name (lower-case letters
     * and digits separated by single spaces) keeps its readable slug: "Docker"
     * is "docker". Any other name gets a readable part, then "--", then the
     * hex encoding of the normalized name: "C--" is "c--632d2d". The hex part
     * decodes back to the normalized name, so distinct names never share a
     * key. A plain slug never contains "--", and hex never contains "-", so
     * the two forms cannot collide either.
     */
    private function slug(string $name): string
    {
        $normalized = (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim($name)));
        if (preg_match('/^[a-z0-9]+( [a-z0-9]+)*$/', $normalized) === 1) {
            return str_replace(' ', '-', $normalized);
        }

        $readable = Str::slug(strtr($normalized, ['+' => ' plus ', '#' => ' sharp ']));

        return ($readable !== '' ? $readable : 'name').'--'.bin2hex($normalized);
    }
}
