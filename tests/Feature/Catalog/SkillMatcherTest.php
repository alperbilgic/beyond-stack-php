<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Models\Skill;
use App\Services\Catalog\SkillMatcher;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SkillMatcherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_matcher_finds_names_and_aliases(): void
    {
        $matcher = app(SkillMatcher::class);

        $found = $matcher->findInText('Built REST APIs with Django and SQL; some Postgres');
        $names = array_map(static fn (Skill $skill): string => $skill->name, $found);

        $this->assertSame(['REST API', 'Django', 'SQL', 'PostgreSQL'], $names);

        $jsOnly = $matcher->findInText('Experienced with JavaScript on the browser');
        $this->assertSame(
            ['JavaScript'],
            array_map(static fn (Skill $skill): string => $skill->name, $jsOnly),
        );

        $this->assertSame(4, $matcher->findByName('laravel')?->id);
        $this->assertSame(4, $matcher->findByName('  LARAVEL  ')?->id);
        $this->assertNull($matcher->findByName('Nonexistent Skill'));
        $this->assertNull($matcher->findByName('   '));
    }

    public function test_matcher_supports_all_contract_aliases(): void
    {
        $matcher = app(SkillMatcher::class);

        $expectedAliases = [
            'REST APIs' => 'REST API',
            'RESTful' => 'REST API',
            'Postgres' => 'PostgreSQL',
            'JS' => 'JavaScript',
            'TS' => 'TypeScript',
            'React' => 'React.js',
            'Node' => 'Node.js',
            'Vue' => 'Vue.js',
            'Golang' => 'Golang',
        ];

        foreach ($expectedAliases as $alias => $targetName) {
            $this->assertArrayHasKey($alias, SkillMatcher::ALIASES);
            $this->assertSame($targetName, SkillMatcher::ALIASES[$alias]);

            $matched = $matcher->findInText("Worked with {$alias} in production.");
            $this->assertSame(
                [$targetName],
                array_map(static fn (Skill $skill): string => $skill->name, $matched),
                "Expected alias '{$alias}' to match '{$targetName}'.",
            );
        }
    }

    public function test_matcher_handles_special_characters_longer_matches_and_deduplication(): void
    {
        $matcher = app(SkillMatcher::class);

        $special = $matcher->findInText('Maintained C#, C++, and .NET Core services.');
        $this->assertSame(
            ['C#', 'C++', '.NET Core'],
            array_map(static fn (Skill $skill): string => $skill->name, $special),
        );

        $this->assertSame([], $matcher->findInText('Visit example.net for details.'));

        // Longer catalog skill names should not trigger shorter overlapping aliases or generic substrings.
        $reactNative = $matcher->findInText('Shipped apps using React Native.');
        $this->assertSame(
            ['React Native'],
            array_map(static fn (Skill $skill): string => $skill->name, $reactNative),
        );

        $restApi = $matcher->findInText('Built a REST API in Laravel.');
        $this->assertSame(
            ['REST API', 'Laravel'],
            array_map(static fn (Skill $skill): string => $skill->name, $restApi),
        );

        // .js framework suffixes must not falsely trigger the JS alias for JavaScript.
        $jsFrameworks = $matcher->findInText('Worked with React.js and Node.js.');
        $this->assertSame(
            ['React.js', 'Node.js'],
            array_map(static fn (Skill $skill): string => $skill->name, $jsFrameworks),
        );

        // Duplicate references via alias and canonical name return the skill once.
        $dedup = $matcher->findInText('Used Postgres and PostgreSQL with RESTful APIs.');
        $this->assertSame(
            ['PostgreSQL', 'REST API'],
            array_map(static fn (Skill $skill): string => $skill->name, $dedup),
        );

        // Non-catalog skills are ignored by catalog matching.
        Skill::factory()->create(['name' => 'PrivateOnlySkill', 'is_catalog' => false]);
        $this->assertNull($matcher->findByName('PrivateOnlySkill'));
        $this->assertSame([], $matcher->findInText('Used PrivateOnlySkill daily.'));
    }

    public function test_matcher_handles_flexible_whitespace_in_multi_word_skills_and_aliases(): void
    {
        $matcher = app(SkillMatcher::class);

        $lineBreakAndDoubleSpace = $matcher->findInText("Built a REST\nAPI with Spring  Boot and REST\u{00A0}APIs");
        $this->assertSame(
            ['REST API', 'Spring Boot'],
            array_map(static fn (Skill $skill): string => $skill->name, $lineBreakAndDoubleSpace),
        );

        $nbsp = $matcher->findInText("Experience with REST\u{00A0}API endpoints.");
        $this->assertSame(
            ['REST API'],
            array_map(static fn (Skill $skill): string => $skill->name, $nbsp),
        );
    }

    public function test_matcher_scrubs_invalid_utf8_bytes_before_matching(): void
    {
        $matcher = app(SkillMatcher::class);

        $found = $matcher->findInText("Python developer \xE9 with SQL");
        $this->assertSame(
            ['Python', 'SQL'],
            array_map(static fn (Skill $skill): string => $skill->name, $found),
        );
    }

    public function test_matcher_handles_aspnet_spaced_js_aliases_and_unlisted_dot_js(): void
    {
        $matcher = app(SkillMatcher::class);

        $aspNet = $matcher->findInText('Built services with ASP.NET Core and legacy ASP.NET.');
        $this->assertSame(
            ['.NET Core', '.NET'],
            array_map(static fn (Skill $skill): string => $skill->name, $aspNet),
        );

        $spacedAndChart = $matcher->findInText('Next JS and Chart.js');
        $this->assertSame(
            ['Next.js'],
            array_map(static fn (Skill $skill): string => $skill->name, $spacedAndChart),
        );

        $allSpacedJs = $matcher->findInText('Used React JS, Node JS, Vue JS, Nest JS, Express JS, and JS.');
        $this->assertSame(
            ['React.js', 'Node.js', 'Vue.js', 'Nest.js', 'Express.js', 'JavaScript'],
            array_map(static fn (Skill $skill): string => $skill->name, $allSpacedJs),
        );
    }
}
