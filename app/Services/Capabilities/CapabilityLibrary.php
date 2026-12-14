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
                    'No confirmed {skill} experience yet, so this starts with a worked example.',
                ),
                new ExerciseTemplate(
                    ExerciseVariant::Practice,
                    "Use {$label} on a small task",
                    "Use {$label} for one small piece of your own project without following a tutorial step by step.",
                    'You can show the result working and explain one choice you made.',
                    45,
                    'This exercise practises {skill} on your own, which the goal requires.',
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
                    '{skill} has no catalog relationships yet, so this exercise starts from your stated outcome.',
                ),
                new ExerciseTemplate(
                    ExerciseVariant::Practice,
                    "Take the first step with {$name}",
                    "Build the first working piece of this outcome with {$name}: {$goal}.",
                    'You can show the first piece of the outcome working.',
                    45,
                    '{skill} has no catalog relationships yet, so this exercise is based on your stated outcome.',
                ),
            ),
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
                        'Before building a route, this makes the request and response you will produce visible.',
                    ),
                    new ExerciseTemplate(
                        ExerciseVariant::Practice,
                        'Compare a GET and a POST request',
                        'Send a GET and a POST request to a sample API and compare their methods, statuses and JSON bodies.',
                        'You can explain why the two responses differ in status and body.',
                        20,
                        'This practises reading {skill} requests and responses before you write your own.',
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
                        'A worked example shows how {skill} maps a route to a JSON response.',
                    ),
                    new ExerciseTemplate(
                        ExerciseVariant::Port,
                        'Port a list endpoint you have written before',
                        'Create GET /tasks in Laravel.',
                        'A request returns two example tasks as JSON.',
                        20,
                        '{evidence}, so this ports that experience to {skill}.',
                    ),
                    new ExerciseTemplate(
                        ExerciseVariant::Practice,
                        'Build your first list endpoint',
                        'Define GET /tasks in Laravel yourself and return two example tasks as JSON from a controller.',
                        'A request returns two example tasks as JSON.',
                        30,
                        'You have not built an endpoint yet, so this practises defining a {skill} route and returning JSON on your own.',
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
                        'A worked example shows how {skill} validates input before you write your own.',
                    ),
                    new ExerciseTemplate(
                        ExerciseVariant::Practice,
                        'Accept a new task',
                        'Create POST /tasks in Laravel that validates the title and returns the new task.',
                        'A valid request returns 201 with the task as JSON, and a request without a title returns 422.',
                        30,
                        'Your list endpoint works, so the next step is accepting input with {skill}.',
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
                        'A worked example shows how {skill} stores and reads tasks.',
                    ),
                    new ExerciseTemplate(
                        ExerciseVariant::Practice,
                        'Store tasks in the database',
                        'Create a tasks table in SQLite with a migration, insert two tasks, and return them from GET /tasks with a query.',
                        'GET /tasks returns the two inserted tasks from the database, and they are still listed after the server restarts.',
                        40,
                        'The outcome keeps tasks between requests, so this practises {skill} storage and queries.',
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
                        'A worked example shows how {skill} guards a route before you protect your own.',
                    ),
                    new ExerciseTemplate(
                        ExerciseVariant::Practice,
                        'Restrict the task endpoints',
                        'Restrict the task endpoints to authenticated requests with a token.',
                        'A request without a valid token gets 401, and a request with one gets the tasks.',
                        35,
                        'Your endpoints already work, so this adds {skill} to restrict who can use them.',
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
                        'A worked example shows how {skill} exercises an endpoint end to end.',
                    ),
                    new ExerciseTemplate(
                        ExerciseVariant::Practice,
                        'Test your task endpoints',
                        'Write a feature test that calls GET /tasks and asserts status 200 and two tasks in the JSON.',
                        'The test passes, and it fails when you break the endpoint.',
                        30,
                        'This practises {skill} on the endpoints you built.',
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
