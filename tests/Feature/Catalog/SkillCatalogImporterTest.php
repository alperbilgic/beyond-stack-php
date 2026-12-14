<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Models\Skill;
use App\Services\Catalog\SkillCatalogImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class SkillCatalogImporterTest extends TestCase
{
    use RefreshDatabase;

    public function test_imports_all_100_skills_with_original_ids(): void
    {
        $importer = app(SkillCatalogImporter::class);

        $count = $importer->import();

        $this->assertSame(100, $count);
        $this->assertDatabaseCount('skills', 100);

        $laravel = Skill::find(4);
        $this->assertNotNull($laravel);
        $this->assertSame('Laravel', $laravel->name);
        $this->assertSame(1, $laravel->parent_id);
        $this->assertTrue($laravel->is_catalog);

        // Verify skills listed before their parents in skills.json kept their parent links.
        $jira = Skill::find(225);
        $this->assertNotNull($jira);
        $this->assertSame('Jira', $jira->name);
        $this->assertSame(60, $jira->parent_id);

        $powerPlatform = Skill::find(749);
        $this->assertNotNull($powerPlatform);
        $this->assertSame('Microsoft Power Platform', $powerPlatform->name);
        $this->assertSame(743, $powerPlatform->parent_id);
    }

    public function test_import_is_idempotent(): void
    {
        $importer = app(SkillCatalogImporter::class);

        $firstCount = $importer->import();
        $firstSnapshot = Skill::query()
            ->orderBy('id')
            ->get(['id', 'name', 'parent_id', 'is_catalog', 'created_at', 'updated_at'])
            ->toArray();

        $this->travel(5)->minutes();

        $secondCount = $importer->import();
        $secondSnapshot = Skill::query()
            ->orderBy('id')
            ->get(['id', 'name', 'parent_id', 'is_catalog', 'created_at', 'updated_at'])
            ->toArray();

        $this->assertSame(100, $firstCount);
        $this->assertSame(100, $secondCount);
        $this->assertDatabaseCount('skills', 100);
        $this->assertSame($firstSnapshot, $secondSnapshot);
    }

    public function test_artisan_catalog_import_command_imports_and_prints_count(): void
    {
        $this->artisan('catalog:import')
            ->expectsOutputToContain('100')
            ->assertSuccessful();

        $this->assertDatabaseCount('skills', 100);
        $this->assertSame('Laravel', Skill::find(4)?->name);
    }

    public function test_import_accepts_custom_json_path_with_out_of_order_parents(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'skills_test_');
        $this->assertIsString($tempFile);

        try {
            file_put_contents($tempFile, json_encode([
                ['id' => 20, 'name' => 'Child Skill', 'parent_id' => 10],
                ['id' => 10, 'name' => 'Parent Skill', 'parent_id' => null],
            ], JSON_THROW_ON_ERROR));

            $count = app(SkillCatalogImporter::class)->import($tempFile);

            $this->assertSame(2, $count);
            $this->assertSame(10, Skill::find(20)?->parent_id);
            $this->assertNull(Skill::find(10)?->parent_id);
        } finally {
            @unlink($tempFile);
        }
    }

    public function test_import_rejects_duplicate_ids(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'skills_dup_test_');
        $this->assertIsString($tempFile);

        try {
            file_put_contents($tempFile, json_encode([
                ['id' => 10, 'name' => 'First Skill', 'parent_id' => null],
                ['id' => 10, 'name' => 'Duplicate Skill', 'parent_id' => null],
            ], JSON_THROW_ON_ERROR));

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Duplicate skill id 10');

            app(SkillCatalogImporter::class)->import($tempFile);
        } finally {
            @unlink($tempFile);
        }
    }
}
