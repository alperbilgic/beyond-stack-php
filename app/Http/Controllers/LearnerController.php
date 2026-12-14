<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreLearnerRequest;
use App\Models\Learner;
use App\Services\Learners\LearnerService;
use App\Support\CurrentLearner;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

final class LearnerController extends Controller
{
    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly LearnerService $learners,
    ) {}

    public function index(): View
    {
        return view('learners.index', [
            'learners' => Learner::query()->orderBy('display_name')->orderBy('id')->get(),
            'current' => $this->currentLearner->get(),
        ]);
    }

    public function store(StoreLearnerRequest $request): RedirectResponse
    {
        $learner = $this->learners->createAndSelect($request->displayName());

        return redirect()->route('home')->with('status', "Created and switched to {$learner->display_name}.");
    }

    public function switch(Learner $learner): RedirectResponse
    {
        $this->learners->switchTo($learner);

        return redirect()->route('home')->with('status', "Switched to {$learner->display_name}.");
    }
}
