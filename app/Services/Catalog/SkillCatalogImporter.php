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
        /** @var array<int, true> $seenIds */
        $seenIds = [];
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

            if (isset($seenIds[$id])) {
                throw new RuntimeException("Duplicate skill id {$id} in catalog.");
            }
            $seenIds[$id] = true;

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
            $existing = Skill::query()
                ->whereIn('id', array_column($rows, 'id'))
                ->get(['id', 'name', 'parent_id', 'is_catalog'])
                ->keyBy('id');

            // Pass 1: insert missing rows with null parent_id so out-of-order parents
            // satisfy the foreign key constraint without rewriting unchanged rows.
            $missingRows = [];
            foreach ($rows as $row) {
                if (! $existing->has($row['id'])) {
                    $missingRows[] = [
                        'id' => $row['id'],
                        'name' => $row['name'],
                        'parent_id' => null,
                        'is_catalog' => true,
                    ];
                }
            }

            if ($missingRows !== []) {
                Skill::query()->upsert($missingRows, ['id'], ['name', 'is_catalog']);
            }

            // Pass 2: link parent_id for newly inserted children and update only changed existing rows.
            $rowsToUpdate = [];
            foreach ($rows as $row) {
                $current = $existing->get($row['id']);

                if ($current === null) {
                    if ($row['parent_id'] !== null) {
                        $rowsToUpdate[] = [
                            'id' => $row['id'],
                            'name' => $row['name'],
                            'parent_id' => $row['parent_id'],
                            'is_catalog' => true,
                        ];
                    }

                    continue;
                }

                if (
                    $current->name !== $row['name']
                    || $current->parent_id !== $row['parent_id']
                    || ! $current->is_catalog
                ) {
                    $rowsToUpdate[] = [
                        'id' => $row['id'],
                        'name' => $row['name'],
                        'parent_id' => $row['parent_id'],
                        'is_catalog' => true,
                    ];
                }
            }

            if ($rowsToUpdate !== []) {
                Skill::query()->upsert($rowsToUpdate, ['id'], ['name', 'parent_id', 'is_catalog']);
            }
        });

        return count($rows);
    }
}
