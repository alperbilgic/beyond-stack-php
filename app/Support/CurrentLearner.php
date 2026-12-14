<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\NoLearnerSelectedException;
use App\Models\Learner;

/**
 * The learner selected in this session (D2: no login, switchable profiles).
 * Every learner-owned query starts from require(), so another learner's ids
 * resolve to 404 inside the current learner's scope.
 */
final class CurrentLearner
{
    public const SESSION_KEY = 'current_learner_id';

    public function get(): ?Learner
    {
        $id = session(self::SESSION_KEY);

        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            return null;
        }

        return Learner::query()->find((int) $id);
    }

    /**
     * @throws NoLearnerSelectedException
     */
    public function require(): Learner
    {
        return $this->get() ?? throw new NoLearnerSelectedException;
    }

    public function set(Learner $learner): void
    {
        session()->put(self::SESSION_KEY, $learner->getKey());
    }
}
