<?php

declare(strict_types=1);

namespace App\View\Components;

use App\Models\Goal;
use App\Models\Learner;
use App\Support\CurrentLearner;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Component;
use Illuminate\View\View;

/**
 * The learner's four stages: Profile, Goal, Skill Gap and Learning Path.
 * Done stages reflect what is saved for the goal being viewed; the current
 * stage is the page the learner is on.
 */
final class JourneyBar extends Component
{
    public function __construct(private readonly CurrentLearner $currentLearner) {}

    public function render(): View
    {
        $learner = $this->currentLearner->get();

        return view('components.journey-bar', [
            'stages' => $learner === null ? [] : $this->stages($learner),
        ]);
    }

    /**
     * @return list<array{label: string, url: ?string, done: bool, current: bool}>
     */
    private function stages(Learner $learner): array
    {
        $goal = $this->viewedGoal($learner);
        $hasPath = $goal !== null && $goal->paths()->exists();

        $done = [
            'profile' => $learner->skills()->exists(),
            'goal' => $goal !== null,
            'gap' => $hasPath || ($goal !== null && $goal->requirements()->exists()),
            'path' => $hasPath,
        ];
        // A stage without its page (no goal yet, or the route is not registered) is plain text.
        $urls = [
            'profile' => $this->url('profile.show'),
            'goal' => $goal !== null ? $this->url('goals.outcome', $goal) : $this->url('goals.create'),
            'gap' => $goal !== null ? $this->url('gap.show', $goal) : null,
            'path' => $goal !== null ? $this->url('path.show', $goal) : null,
        ];
        $labels = [
            'profile' => '1. Profile',
            'goal' => '2. Goal',
            'gap' => '3. Skill Gap',
            'path' => '4. Learning Path',
        ];

        $current = $this->currentStage($done);

        $stages = [];
        foreach ($labels as $key => $label) {
            $stages[] = [
                'label' => $label,
                'url' => $urls[$key],
                'done' => $done[$key],
                'current' => $key === $current,
            ];
        }

        return $stages;
    }

    private function url(string $name, ?Goal $goal = null): ?string
    {
        return Route::has($name) ? route($name, $goal !== null ? [$goal] : []) : null;
    }

    /**
     * The goal in the URL when it is the learner's own, else the current goal.
     */
    private function viewedGoal(Learner $learner): ?Goal
    {
        $id = request()->route('goal');
        $viewed = is_string($id) ? $learner->goals()->find((int) $id) : null;

        return $viewed ?? $learner->currentGoal();
    }

    /**
     * The stage of the page being viewed; on other pages the first stage that
     * is not done, or none when all are.
     *
     * @param  array<string, bool>  $done
     */
    private function currentStage(array $done): ?string
    {
        $route = request()->route()?->getName() ?? '';

        return match (true) {
            str($route)->is('profile.*') => 'profile',
            str($route)->is(['goals.create', 'goals.store-*', 'goals.outcome*', 'goals.edit', 'goals.update']) => 'goal',
            str($route)->is('gap.*') => 'gap',
            str($route)->is(['path.*', 'steps.*', 'revision.*']) => 'path',
            default => array_search(false, $done, true) ?: null,
        };
    }
}
