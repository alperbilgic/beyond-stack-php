<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreLearnerRequest;
use App\Models\Learner;
use App\Support\CurrentLearner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class LearnerController extends Controller
{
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
        $name = $request->displayName();

        $learner = Learner::query()->create([
            'slug' => $this->uniqueSlug($name),
            'display_name' => $name,
        ]);

        $this->currentLearner->set($learner);

        return redirect()->route('home')->with('status', "Created and switched to {$learner->display_name}.");
    }

    public function switch(Learner $learner): RedirectResponse
    {
        $this->currentLearner->set($learner);

        return redirect()->route('home')->with('status', "Switched to {$learner->display_name}.");
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $base = $base === '' ? 'learner' : $base;

        $slug = $base;
        for ($suffix = 2; Learner::query()->where('slug', $slug)->exists(); $suffix++) {
            $slug = "{$base}-{$suffix}";
        }

        return $slug;
    }
}
