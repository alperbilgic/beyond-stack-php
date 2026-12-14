<?php

declare(strict_types=1);

namespace App\Services\Learners;

use App\Models\Learner;
use App\Support\CurrentLearner;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Creates learners and selects the current one (D2: no login, switchable
 * profiles).
 */
final class LearnerService
{
    private const MAX_SLUG_ATTEMPTS = 5;

    public function __construct(private readonly CurrentLearner $currentLearner) {}

    /**
     * Creates a learner with a unique slug, then selects it. The selection
     * changes only once the row is saved.
     *
     * @throws UniqueConstraintViolationException when every slug attempt conflicts
     */
    public function createAndSelect(string $displayName): Learner
    {
        $learner = $this->createWithUniqueSlug($displayName);
        $this->currentLearner->set($learner);

        return $learner;
    }

    public function switchTo(Learner $l): void
    {
        $this->currentLearner->set($l);
    }

    /**
     * A concurrent request can take the free slug between the lookup and the
     * insert. The unique index then rejects the insert, and the next free
     * candidate is tried. There is no savepoint: a request runs no outer
     * transaction, and SQLite rolls back only the failed statement.
     */
    private function createWithUniqueSlug(string $displayName): Learner
    {
        $base = Str::slug($displayName);
        $base = $base === '' ? 'learner' : $base;
        $suffix = 1;

        for ($attempt = 1; ; $attempt++) {
            [$slug, $suffix] = $this->nextFreeSlug($base, $suffix);

            try {
                return Learner::query()->create([
                    'slug' => $slug,
                    'display_name' => $displayName,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::MAX_SLUG_ATTEMPTS) {
                    throw $e;
                }
                $suffix++;
            }
        }
    }

    /**
     * The first free candidate from $suffix on: the base itself for suffix 1,
     * then base-2, base-3 and so on.
     *
     * @return array{string, int}
     */
    private function nextFreeSlug(string $base, int $suffix): array
    {
        $candidate = fn (int $n): string => $n === 1 ? $base : "{$base}-{$n}";

        while (Learner::query()->where('slug', $candidate($suffix))->exists()) {
            $suffix++;
        }

        return [$candidate($suffix), $suffix];
    }
}
