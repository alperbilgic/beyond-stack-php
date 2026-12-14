<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreLearnerRequest;
use App\Models\Learner;
use App\Support\CurrentLearner;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class LearnerController extends Controller
{
    private const MAX_SLUG_ATTEMPTS = 5;

    public function __construct(private readonly CurrentLearner $currentLearner) {}

    public function index(): View
    {
        return view('learners.index', [
            'learners' => Learner::query()->orderBy('display_name')->orderBy('id')->get(),
            'current' => $this->currentLearner->get(),
        ]);
    }

    public function store(StoreLearnerRequest $request): RedirectResponse
    {
        $learner = $this->createWithUniqueSlug($request->displayName());

        // Select the learner only once its row is saved.
        $this->currentLearner->set($learner);

        return redirect()->route('home')->with('status', "Created and switched to {$learner->display_name}.");
    }

    public function switch(Learner $learner): RedirectResponse
    {
        $this->currentLearner->set($learner);

        return redirect()->route('home')->with('status', "Switched to {$learner->display_name}.");
    }

    /**
     * A concurrent request can take the free slug between the lookup and the
     * insert. The unique index then rejects the insert, and the next free
     * candidate is tried.
     */
    private function createWithUniqueSlug(string $name): Learner
    {
        $base = Str::slug($name);
        $base = $base === '' ? 'learner' : $base;
        $suffix = 1;

        for ($attempt = 1; ; $attempt++) {
            [$slug, $suffix] = $this->nextFreeSlug($base, $suffix);

            try {
                return Learner::query()->create([
                    'slug' => $slug,
                    'display_name' => $name,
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
