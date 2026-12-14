@extends('layouts.app')

@inject('currentLearner', 'App\Support\CurrentLearner')
@inject('dailyBudget', 'App\Services\Budget\DailyBudgetService')

@section('title', 'Learning path')

@push('styles')
<style>
    .path-meta,
    .step-header,
    .step-summary {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.5rem 1.25rem;
    }

    .step-header,
    .step-summary {
        justify-content: space-between;
        gap: 0.5rem 1rem;
    }

    /* A private skill name can be 100 characters without a space. */
    .step {
        overflow-wrap: anywhere;
    }

    .step .badge {
        max-width: 100%;
        white-space: normal;
        border-radius: var(--radius-md);
    }

    summary {
        cursor: pointer;
        font-weight: 600;
    }

    /* Beside the disclosure marker, not on the line below it. */
    .step-summary {
        display: inline-flex;
        width: calc(100% - 1.5rem);
        vertical-align: top;
        font-weight: 400;
    }

    h4 {
        margin: 0 0 0.25rem;
        font-size: 0.95rem;
    }

    .step-details {
        display: grid;
        gap: 0.5rem;
        margin: 0;
    }

    .step-details dt {
        font-weight: 600;
        color: var(--ink-secondary);
        font-size: 0.875rem;
    }

    .step-details dd {
        margin: 0;
    }

    .micro-steps li + li {
        margin-top: 0.4rem;
    }

    /* The checklist the script adds; without JavaScript the list stays plain. */
    .micro-steps .check {
        display: inline-grid;
        grid-template-columns: auto minmax(0, 1fr);
        gap: 0.5rem;
        align-items: start;
        width: 100%;
        vertical-align: top;
    }

    .micro-steps input {
        margin: 0.25rem 0 0;
    }

    .micro-steps input:checked + label {
        color: var(--ink-secondary);
        text-decoration: line-through;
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

    <div class="page-header hero">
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
                <div class="path-meta num">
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

                {{--
                    The counts behind ProgressService::progressPercent, as on the dashboard: required
                    steps, where a skipped one is resolved too. With only optional steps, all of them
                    count, by completion until the path is finished.
                --}}
                @php
                    $requiredSteps = $steps->reject(fn (\App\Models\LearningStep $step): bool => (bool) $step->is_optional);
                    $barTotal = $requiredSteps->isNotEmpty() ? $requiredSteps->count() : $steps->count();
                    $barDone = match (true) {
                        $summary->isComplete => $barTotal,
                        $requiredSteps->isNotEmpty() => $requiredSteps->where('status', '!==', \App\Enums\StepStatus::Pending)->count(),
                        default => count($summary->completedStepIds),
                    };
                @endphp
                <x-progress-bar
                    :completed="$barDone"
                    :total="$barTotal"
                    :remaining-minutes="$summary->remainingMinutes"
                />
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

                @php
                    $instructions = $nextStep->instructionList();
                @endphp

                <x-card title="Next exercise" id="next-exercise">
                    <article class="step step-next stack">
                        <div class="step-header">
                            <h3>{{ $nextStep->title }}</h3>
                            <div class="form-inline">
                                <x-badge tone="info">{{ $nextStep->skill_label }}</x-badge>
                                @if ($nextStep->is_optional)
                                    <x-badge tone="muted">Optional</x-badge>
                                @endif
                                <span class="muted num">{{ $nextStep->estimated_minutes }} minutes</span>
                            </div>
                        </div>

                        <div>
                            <h4>Exercise</h4>
                            <p data-step-mission>{{ $nextStep->exercise }}</p>
                        </div>

                        @if ($instructions !== [])
                            <ol
                                class="micro-steps"
                                data-step-instructions
                                data-checklist-key="{{ $goal->learner_id }}:{{ $path->id }}:{{ $nextStep->id }}:{{ $nextStep->instructionsDigest() }}"
                            >
                                @foreach ($instructions as $instruction)
                                    <li>{{ $instruction }}</li>
                                @endforeach
                            </ol>
                        @endif

                        <div>
                            <h4>Why now</h4>
                            <p data-step-rationale>{{ $nextStep->rationale }}</p>
                        </div>

                        <div class="callout callout-success" data-step-criterion>
                            <h4>Done when</h4>
                            <p><span class="muted">Completion criterion:</span> {{ $nextStep->completion_criterion }}</p>
                        </div>

                        <form method="POST" action="{{ route('steps.complete', $nextStep) }}" class="stack" data-step-complete-form>
                            @csrf
                            <p class="muted">Check the criterion first: {{ $nextStep->completion_criterion }}</p>
                            <div>
                                <button type="submit" class="btn btn-primary">Mark complete</button>
                            </div>
                        </form>
                    </article>
                </x-card>

                @if ($instructions !== [])
                    <script>
                        (function () {
                            var list = document.querySelector('ol[data-checklist-key]');
                            if (!list) {
                                return;
                            }

                            var key = 'bs-checklist:' + list.getAttribute('data-checklist-key');
                            var items = Array.prototype.slice.call(list.children);
                            var boxes = [];
                            var checked = [];

                            // Storage may be blocked or hold anything; then the list starts empty.
                            try {
                                var stored = JSON.parse(window.localStorage.getItem(key));
                                var valid = Array.isArray(stored) && stored.every(function (index) {
                                    return Number.isInteger(index) && index >= 0 && index < items.length;
                                });
                                checked = valid ? stored : [];
                            } catch (error) {
                                checked = [];
                            }

                            function save() {
                                var indices = [];
                                boxes.forEach(function (box, index) {
                                    if (box.checked) {
                                        indices.push(index);
                                    }
                                });

                                try {
                                    window.localStorage.setItem(key, JSON.stringify(indices));
                                } catch (error) {
                                    // The ticks then last only as long as the page.
                                }
                            }

                            items.forEach(function (item, index) {
                                var row = document.createElement('span');
                                var box = document.createElement('input');
                                var label = document.createElement('label');

                                row.className = 'check';
                                box.type = 'checkbox';
                                box.id = 'micro-step-' + index;
                                box.checked = checked.indexOf(index) !== -1;
                                box.addEventListener('change', save);
                                label.htmlFor = box.id;
                                label.textContent = item.textContent.trim();

                                row.appendChild(box);
                                row.appendChild(label);
                                item.textContent = '';
                                item.appendChild(row);
                                boxes.push(box);
                            });
                        })();
                    </script>
                @endif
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
                <ol class="stepper">
                    @foreach ($steps as $step)
                        @php
                            $isCompleted = $step->status === \App\Enums\StepStatus::Completed;
                            $isSkipped = $step->status === \App\Enums\StepStatus::Skipped;
                            $isNext = $summary->nextStepId === $step->id;
                            $stepClasses = trim('step stack '.($isCompleted ? 'step-completed' : ($isNext ? 'step-next' : '')));
                            // Completed and upcoming steps stay compact. Optional ones open once only they are left.
                            $isCollapsible = ! $isNext;
                            $isOpen = ! $isCompleted && $step->is_optional && $summary->isComplete;
                        @endphp
                        <li @class(['stepper-item', 'is-done' => $isCompleted, 'is-active' => $isNext])>
                            <article class="{{ $stepClasses }}" id="step-{{ $step->id }}">
                                @if ($isCompleted)
                                    <details>
                                        <summary>
                                            <span class="step-summary">
                                                <strong>{{ $loop->iteration }}. {{ $step->title }}</strong>
                                                <span class="form-inline">
                                                    <x-badge tone="info">{{ $step->skill_label }}</x-badge>
                                                    @if ($step->is_optional)
                                                        <x-badge tone="muted">Optional</x-badge>
                                                    @endif
                                                    <x-badge tone="success">Completed</x-badge>
                                                    <span class="muted num">{{ $step->estimated_minutes }} minutes</span>
                                                </span>
                                            </span>
                                        </summary>
                                @else
                                    <div class="step-header">
                                        <h3>{{ $loop->iteration }}. {{ $step->title }}</h3>
                                        <div class="form-inline">
                                            <x-badge tone="info">{{ $step->skill_label }}</x-badge>
                                            @if ($step->is_optional)
                                                <x-badge tone="muted">Optional</x-badge>
                                            @endif
                                            @if ($isNext)
                                                <x-badge tone="info">Up next</x-badge>
                                            @elseif ($isSkipped)
                                                <x-badge tone="muted">Skipped</x-badge>
                                            @else
                                                <x-badge tone="muted">Pending</x-badge>
                                            @endif
                                            <span class="muted num">{{ $step->estimated_minutes }} minutes</span>
                                        </div>
                                    </div>
                                    @if ($isCollapsible)
                                        <details @if ($isOpen) open @endif>
                                            <summary>Exercise details</summary>
                                    @endif
                                @endif

                                <div class="stack">
                                    <dl class="step-details">
                                        <div>
                                            <dt>Exercise</dt>
                                            <dd>{{ $step->exercise }}</dd>
                                        </div>
                                        {{-- The next step's instructions are in the spotlight above. --}}
                                        @if (! $isNext && $step->instructionList() !== [])
                                            <div>
                                                <dt>Steps</dt>
                                                <dd>
                                                    <ol class="micro-steps">
                                                        @foreach ($step->instructionList() as $instruction)
                                                            <li>{{ $instruction }}</li>
                                                        @endforeach
                                                    </ol>
                                                </dd>
                                            </div>
                                        @endif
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
                                </div>

                                @if ($isCollapsible)
                                    </details>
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
