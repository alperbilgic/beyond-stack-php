<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Models\Skill;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SkillCatalogImporter
{
    public function import(?string $path = null): int
    {
        $filePath = $path ?? base_path('skills.json');

        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException("Skill catalog file not found or unreadable: {$filePath}");
        }

        $contents = file_get_contents($filePath);
        if ($contents === false) {
            throw new RuntimeException("Unable to read skill catalog file: {$filePath}");
        }

        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException("Skill catalog JSON must decode to a list: {$filePath}");
        }

        $rows = [];
        foreach ($decoded as $index => $entry) {
            if (! is_array($entry)) {
                throw new RuntimeException("Invalid skill catalog entry at index {$index}.");
            }

            $id = $entry['id'] ?? null;
            $name = $entry['name'] ?? null;
            $parentId = $entry['parent_id'] ?? null;

            if (! is_int($id) || $id <= 0) {
                throw new RuntimeException("Invalid skill id at index {$index}.");
            }

            if (! is_string($name) || trim($name) === '') {
                throw new RuntimeException("Invalid skill name for id {$id}.");
            }

            if ($parentId !== null && (! is_int($parentId) || $parentId <= 0)) {
                throw new RuntimeException("Invalid parent_id for skill id {$id}.");
            }

            $rows[] = [
                'id' => $id,
                'name' => trim($name),
                'parent_id' => $parentId,
            ];
        }

        if ($rows === []) {
            return 0;
        }

        DB::transaction(static function () use ($rows): void {
            // Pass 1: insert all skills without requiring parent rows to exist yet,
            // preserving existing parent_id values on conflict for already-imported rows.
            $firstPass = array_map(static fn (array $row): array => [
                'id' => $row['id'],
                'name' => $row['name'],
                'parent_id' => null,
                'is_catalog' => true,
            ], $rows);

            Skill::query()->upsert($firstPass, ['id'], ['name', 'is_catalog']);

            // Pass 2: now every parent id exists, so parent_id foreign keys can be set safely.
            $secondPass = array_map(static fn (array $row): array => [
                'id' => $row['id'],
                'name' => $row['name'],
                'parent_id' => $row['parent_id'],
                'is_catalog' => true,
            ], $rows);

            Skill::query()->upsert($secondPass, ['id'], ['name', 'parent_id', 'is_catalog']);
        });

        return count($rows);
    }
}
