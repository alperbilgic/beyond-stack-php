<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Models\Skill;
use App\Services\Catalog\SkillGraphService;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SkillGraphServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_graph_parent_children_ancestors_related(): void
    {
        $graph = app(SkillGraphService::class);

        $laravel = Skill::findOrFail(4);
        $php = Skill::findOrFail(1);
        $postgres = Skill::findOrFail(14);
        $sql = Skill::findOrFail(92);
        $mysql = Skill::findOrFail(5);

        $this->assertTrue($php->is($graph->parent($laravel)));
        $this->assertNull($graph->parent($php));

        $phpChildren = $graph->children($php);
        $this->assertTrue($phpChildren->contains(fn (Skill $skill): bool => $skill->is($laravel)));
        $this->assertSame(['Laravel', 'WordPress'], $phpChildren->pluck('name')->all());

        $postgresAncestors = $graph->ancestors($postgres);
        $this->assertCount(1, $postgresAncestors);
        $this->assertTrue($sql->is($postgresAncestors[0]));
        $this->assertSame([], $graph->ancestors($php));

        // Multi-level ancestor chain: nearest first.
        $powerBi = Skill::findOrFail(130);
        $this->assertSame(
            ['Microsoft Power Platform', 'MS 365'],
            array_map(static fn (Skill $skill): string => $skill->name, $graph->ancestors($powerBi)),
        );

        $postgresRelated = $graph->related($postgres);
        $this->assertTrue($postgresRelated->contains(fn (Skill $skill): bool => $skill->is($mysql)));
        $this->assertFalse($postgresRelated->contains(fn (Skill $skill): bool => $skill->is($postgres)));
        $this->assertTrue($graph->related($php)->isEmpty());

        $this->assertTrue($graph->hasRelationships($laravel));
        $this->assertTrue($graph->hasRelationships($php));

        $unlisted = Skill::factory()->create([
            'name' => 'Custom Isolated Skill',
            'parent_id' => null,
            'is_catalog' => false,
        ]);

        $this->assertFalse($graph->hasRelationships($unlisted));
    }
}
