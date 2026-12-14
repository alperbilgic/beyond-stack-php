@extends('layouts.app')

@inject('currentLearner', 'App\Support\CurrentLearner')
@inject('dailyBudget', 'App\Services\Budget\DailyBudgetService')

@section('title', 'Learning path')

@push('styles')
<style>
    .path-header {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: flex-start;
        gap: 0.75rem 1rem;
    }

    .path-meta {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.5rem 1.25rem;
    }

    .step-header {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: baseline;
        gap: 0.5rem 1rem;
    }

    .step-details {
        display: grid;
        gap: 0.5rem;
        margin: 0;
    }

    .step-details dt {
        font-weight: 600;
        color: var(--color-muted);
        font-size: 0.875rem;
    }

    .step-details dd {
        margin: 0;
    }

    .step-list {
        list-style: none;
        padding: 0;
        margin: 0;
    }

    .path-layout {
        display: grid;
        grid-template-columns: minmax(0, 1fr) minmax(16rem, 20rem);
        gap: var(--space);
        align-items: start;
    }

    @media (max-width: 52rem) {
        .path-layout {
            grid-template-columns: minmax(0, 1fr);
        }
    }
</style>
@endpush

@section('content')
    @php
        $budgetLearner = $currentLearner->get();
        $today = \Carbon\CarbonImmutable::today();
        $dailyFocus = ($budgetLearner !== null && $path !== null)
            ? $dailyBudget->focusFor($budgetLearner, $path, $today)
            : null;
        if ($budgetLearner !== null) {
            $dailyBudget->touch($budgetLearner, $today);
        }
    @endphp

    <div class="path-header">
        <div class="stack">
            <h1>Learning path</h1>
            <p><strong>{{ $outcomeText }}</strong></p>
            @if ($goal->scope_notes)
                <p class="muted">{{ $goal->scope_notes }}</p>
            @endif
        </div>

        <div class="form-inline">
            @if (Route::has('gap.show'))
                <a class="btn btn-secondary" href="{{ route('gap.show', $goal) }}">Review skill gap</a>
            @endif
            @if (Route::has('goals.edit'))
                <a class="btn btn-secondary" href="{{ route('goals.edit', $goal) }}">Edit goal</a>
            @endif
        </div>
    </div>

    <div class="path-layout">
        <div class="stack">
    @if ($path === null || $summary === null)
        <x-card title="No path yet">
            <p>No learning path has been built for this goal yet.</p>
            <div class="form-inline">
                @if (Route::has('gap.show'))
                    <a class="btn btn-primary" href="{{ route('gap.show', $goal) }}">Review skill gap</a>
                @else
                    <a class="btn btn-secondary" href="{{ route('home') }}">Back to dashboard</a>
                @endif
            </div>
        </x-card>
    @else
        @if ($isBasicFallback)
            @php
                $canRetry = Route::has('path.retry');
                $basicMessage = match (true) {
                    $summary->isComplete && $canRetry => 'This path was built in basic mode while the LLM was unavailable. You can retry personalization to revise it.',
                    $summary->isComplete => 'This path was built in basic mode while the LLM was unavailable.',
                    $canRetry => 'You can start this basic path now or retry personalization when the LLM is available.',
                    default => 'You can start this basic path now while the LLM is unavailable.',
                };
            @endphp
            <x-alert type="warning">
                <div class="form-inline">
                    <strong>{{ $modeLabel }}</strong>
                    <span>{{ $basicMessage }}</span>
                    @if ($canRetry)
                        <form method="POST" action="{{ route('path.retry', $goal) }}">
                            @csrf
                            <button type="submit" class="btn btn-secondary btn-small">Retry personalization</button>
                        </form>
                    @endif
                </div>
            </x-alert>
        @endif

        @if ($steps->isEmpty())
            <x-card title="No exercises needed">
                <p>Your experience already covers this outcome, so this path has no required exercises.</p>
                <div class="form-inline">
                    @if (Route::has('gap.show'))
                        <a class="btn btn-secondary" href="{{ route('gap.show', $goal) }}">Review skill gap</a>
                    @endif
                    @if (Route::has('goals.edit'))
                        <a class="btn btn-secondary" href="{{ route('goals.edit', $goal) }}">Refine the goal</a>
                    @endif
                </div>
            </x-card>

            @if ($carriedItems !== [])
                <x-card title="What counted toward this goal">
                    <p class="muted">Your prior experience carried over and covered these requirements.</p>
                    <ul>
                        @foreach ($carriedItems as $item)
                            <li>
                                <strong>{{ $item['label'] }}</strong> — {{ $item['evidence'] }}
                            </li>
                        @endforeach
                    </ul>
                </x-card>
            @endif
        @else
            <x-card title="Progress">
                <div class="path-meta">
                    @if (! $isBasicFallback && $modeLabel !== null)
                        <x-badge tone="info">{{ $modeLabel }}</x-badge>
                    @endif
                    @if ($summary->isComplete)
                        <x-badge tone="success">Completed</x-badge>
                    @endif
                    <span><strong>Total estimated time:</strong> {{ $summary->totalMinutes }} minutes</span>
                    <span><strong>Time left:</strong> {{ $summary->remainingMinutes }} minutes</span>
                    <span class="muted">
                        {{ count($summary->completedStepIds) }} of {{ $steps->count() }} {{ Str::plural('step', $steps->count()) }} completed
                    </span>
                </div>

                <div class="progress" role="progressbar" aria-valuenow="{{ $progressPercent }}" aria-valuemin="0" aria-valuemax="100" aria-label="Learning path progress">
                    <div class="progress-bar" style="width: {{ $progressPercent }}%"></div>
                </div>
            </x-card>

            @if ($summary->isComplete)
                <x-card title="Path completed">
                    <p>You completed the required exercises for <strong>{{ $outcomeText }}</strong>.</p>

                    @if ($completedSteps->isNotEmpty())
                        <h3>What you accomplished</h3>
                        <ul>
                            @foreach ($completedSteps as $completedStep)
                                <li>
                                    <strong>{{ $completedStep->title }}</strong>
                                    <span class="muted">({{ $completedStep->skill_label }})</span>
                                    — {{ $completedStep->completion_criterion }}
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    @if ($openOptionalSteps->isNotEmpty())
                        <p class="muted">
                            {{ $openOptionalSteps->count() }} optional {{ Str::plural('exercise', $openOptionalSteps->count()) }}
                            {{ $openOptionalSteps->count() === 1 ? 'is' : 'are' }} still available below if you want extra practice.
                        </p>
                    @endif
                </x-card>
            @elseif ($nextStep !== null)
                @if ($dailyFocus !== null && $budgetLearner !== null)
                    @include('budget._focus', [
                        'focus' => $dailyFocus,
                        'nextStep' => $nextStep,
                        'outcomeText' => $outcomeText,
                        'learner' => $budgetLearner,
                    ])
                @endif

                <x-card title="Next exercise" id="next-exercise">
                    <article class="step step-next stack">
                        <div class="step-header">
                            <h3>{{ $nextStep->title }}</h3>
                            <div class="form-inline">
                                <x-badge tone="info">{{ $nextStep->skill_label }}</x-badge>
                                @if ($nextStep->is_optional)
                                    <x-badge tone="muted">Optional</x-badge>
                                @endif
                                <span class="muted">{{ $nextStep->estimated_minutes }} minutes</span>
                            </div>
                        </div>

                        <dl class="step-details">
                            <div>
                                <dt>Exercise</dt>
                                <dd>{{ $nextStep->exercise }}</dd>
                            </div>
                            <div>
                                <dt>Why now</dt>
                                <dd>{{ $nextStep->rationale }}</dd>
                            </div>
                            <div>
                                <dt>Completion criterion</dt>
                                <dd>{{ $nextStep->completion_criterion }}</dd>
                            </div>
                        </dl>

                        <form method="POST" action="{{ route('steps.complete', $nextStep) }}" class="stack">
                            @csrf
                            <p class="muted">Check the criterion first: {{ $nextStep->completion_criterion }}</p>
                            <div>
                                <button type="submit" class="btn btn-primary">Mark complete</button>
                            </div>
                        </form>
                    </article>
                </x-card>
            @endif

            @if ($carriedItems !== [])
                <x-card title="What counted toward this goal">
                    <p class="muted">Your prior experience carried over and shortened this path.</p>
                    <ul>
                        @foreach ($carriedItems as $item)
                            <li>
                                <strong>{{ $item['label'] }}</strong> — {{ $item['evidence'] }}
                            </li>
                        @endforeach
                    </ul>
                </x-card>
            @endif

            <x-card title="All exercises">
                <ol class="step-list stack">
                    @foreach ($steps as $step)
                        @php
                            $isCompleted = $step->status === \App\Enums\StepStatus::Completed;
                            $isSkipped = $step->status === \App\Enums\StepStatus::Skipped;
                            $isNext = $summary->nextStepId === $step->id;
                            $stepClasses = trim('step stack '.($isCompleted ? 'step-completed' : ($isNext ? 'step-next' : '')));
                        @endphp
                        <li>
                            <article class="{{ $stepClasses }}" id="step-{{ $step->id }}">
                                <div class="step-header">
                                    <h3>{{ $loop->iteration }}. {{ $step->title }}</h3>
                                    <div class="form-inline">
                                        <x-badge tone="info">{{ $step->skill_label }}</x-badge>
                                        @if ($step->is_optional)
                                            <x-badge tone="muted">Optional</x-badge>
                                        @endif
                                        @if ($isCompleted)
                                            <x-badge tone="success">Completed</x-badge>
                                        @elseif ($isNext)
                                            <x-badge tone="info">Up next</x-badge>
                                        @elseif ($isSkipped)
                                            <x-badge tone="muted">Skipped</x-badge>
                                        @else
                                            <x-badge tone="muted">Pending</x-badge>
                                        @endif
                                        <span class="muted">{{ $step->estimated_minutes }} minutes</span>
                                    </div>
                                </div>

                                <dl class="step-details">
                                    <div>
                                        <dt>Exercise</dt>
                                        <dd>{{ $step->exercise }}</dd>
                                    </div>
                                    <div>
                                        <dt>Why now</dt>
                                        <dd>{{ $step->rationale }}</dd>
                                    </div>
                                    <div>
                                        <dt>Completion criterion</dt>
                                        <dd>{{ $step->completion_criterion }}</dd>
                                    </div>
                                </dl>

                                @if ($isCompleted)
                                    <p class="muted">
                                        Completed{{ $step->completed_at ? ' on '.$step->completed_at->toFormattedDateString() : '' }}.
                                    </p>
                                @elseif ($isNext)
                                    <p><a class="btn-link" href="#next-exercise">Work on this in Next exercise above</a></p>
                                @elseif (! $isSkipped)
                                    <form method="POST" action="{{ route('steps.complete', $step) }}" class="stack">
                                        @csrf
                                        <p class="muted">Check the criterion first: {{ $step->completion_criterion }}</p>
                                        <div>
                                            <button type="submit" class="btn btn-secondary">Mark complete</button>
                                        </div>
                                    </form>
                                @endif
                            </article>
                        </li>
                    @endforeach
                </ol>
            </x-card>
        @endif

        @if ($historySteps->isNotEmpty())
            <x-card title="Earlier completed work">
                <p class="muted">A revision took these outcomes out of this goal. Your completed work is kept here and does not count toward the time left.</p>
                <ul>
                    @foreach ($historySteps as $historyStep)
                        <li class="step step-completed">
                            <strong>{{ $historyStep->title }}</strong>
                            <span class="muted">({{ $historyStep->skill_label }})</span>
                            <x-badge tone="success">Completed</x-badge>
                            <x-badge tone="muted">{{ \App\Services\Path\PathRevisionService::NO_LONGER_PART }}</x-badge>
                        </li>
                    @endforeach
                </ul>
            </x-card>
        @endif
    @endif
        </div>

        @if ($budgetLearner !== null)
            <aside class="stack" aria-label="Daily time budget">
                @include('budget._form', ['learner' => $budgetLearner])
            </aside>
        @endif
    </div>
@endsection
