<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Models\Skill;
use Illuminate\Database\Eloquent\Collection;

final class SkillGraphService
{
    public function parent(Skill $skill): ?Skill
    {
        if ($skill->parent_id === null) {
            return null;
        }

        return $skill->parent()->first();
    }

    /**
     * @return Collection<int, Skill>
     */
    public function children(Skill $skill): Collection
    {
        return $skill->children()
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * Returns ancestors ordered nearest first.
     *
     * @return list<Skill>
     */
    public function ancestors(Skill $skill): array
    {
        $ancestors = [];
        $visited = [$skill->id => true];
        $current = $skill;

        while ($current->parent_id !== null) {
            if (isset($visited[$current->parent_id])) {
                break;
            }

            $parent = $current->parent()->first();
            if ($parent === null) {
                break;
            }

            $visited[$parent->id] = true;
            $ancestors[] = $parent;
            $current = $parent;
        }

        return $ancestors;
    }

    /**
     * Returns sibling skills sharing the same parent.
     *
     * @return Collection<int, Skill>
     */
    public function related(Skill $skill): Collection
    {
        if ($skill->parent_id === null) {
            return new Collection;
        }

        return Skill::query()
            ->where('parent_id', $skill->parent_id)
            ->whereKeyNot($skill->getKey())
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    public function hasRelationships(Skill $skill): bool
    {
        if ($skill->parent_id !== null) {
            return true;
        }

        return $skill->children()->exists();
    }
}
