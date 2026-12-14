@extends('layouts.app')

@section('title', 'Dashboard')

@push('styles')
<style>
    .hero {
        min-width: 0;
        overflow-wrap: anywhere;
    }

    .eyebrow {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.5rem;
        font-size: 0.875rem;
        font-weight: 600;
        color: var(--ink-secondary);
    }

    .tag-list,
    .known-skills {
        display: flex;
        flex-wrap: wrap;
        gap: 0.35rem;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    /* A custom skill name can be 100 characters with no spaces. */
    .tag-list .badge,
    .known-skills .badge {
        min-width: 0;
        max-width: 100%;
        overflow-wrap: anywhere;
        white-space: normal;
        border-radius: var(--radius-md);
    }
</style>
@endpush

@section('content')
    <div class="page-header">
        <h1>Welcome, {{ $learner->display_name }}</h1>
    </div>

    <section class="hero stack">
        @if ($goal === null)
            <h2>Set your goal</h2>
            <p>You have no goal yet. Pick skills to learn or describe what you want to build.</p>
            @if (Route::has('goals.create'))
                <p><a class="btn btn-primary" href="{{ route('goals.create') }}">Set a goal</a></p>
            @endif
        @else
            <div>
                <p class="eyebrow">Your goal <x-badge tone="info">{{ ucfirst($goal->status->value) }}</x-badge></p>
                <h2>{{ $goal->agreed_outcome ?: $goal->raw_input }}</h2>
            </div>

            @if ($targetSkillLabels !== [])
                <div>
                    <p class="eyebrow">Skills to master</p>
                    <ul class="tag-list">
                        @foreach ($targetSkillLabels as $label)
                            <li class="badge badge-primary">{{ $label }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($progressSummary !== null && $progressTotal > 0)
                <x-progress-bar :completed="$progressCompleted" :total="$progressTotal" :remaining-minutes="$progressSummary->remainingMinutes" />
            @endif

            <div class="stack">
                <h3>Next exercise</h3>
                @if ($nextStep !== null)
                    <div class="step step-next">
                        <p><strong>{{ $nextStep->title }}</strong></p>
                        <p>{{ $nextStep->exercise }}</p>
                        <p class="muted num">{{ $nextStep->estimated_minutes }} minutes · {{ $nextStep->skill_label }}</p>
                    </div>
                @elseif ($pathCompleted)
                    <p><x-badge tone="success">Path completed</x-badge></p>
                    <p>Every required exercise in your path is done.</p>
                    @if ($openOptionalSteps > 0)
                        <p class="muted">{{ $openOptionalSteps }} optional {{ Str::plural('exercise', $openOptionalSteps) }} {{ $openOptionalSteps === 1 ? 'is' : 'are' }} still open.</p>
                    @endif
                @elseif ($path !== null)
                    <p>Every exercise in your path is done.</p>
                @else
                    <p>No path yet. Your path appears here once your goal is set.</p>
                @endif

                <div class="form-inline">
                    @if ($path !== null)
                        @if (Route::has('path.show'))
                            <a class="btn btn-primary" href="{{ route('path.show', $goal) }}">Open path</a>
                        @endif
                    @elseif (blank($goal->agreed_outcome))
                        @if (Route::has('goals.outcome'))
                            <a class="btn btn-primary" href="{{ route('goals.outcome', $goal) }}">Write the outcome</a>
                        @endif
                    @else
                        @if (Route::has('gap.show'))
                            <a class="btn btn-primary" href="{{ route('gap.show', $goal) }}">Review skill gap</a>
                        @endif
                        @if ($goal->status === \App\Enums\GoalStatus::Draft && Route::has('goals.outcome'))
                            <a class="btn btn-secondary" href="{{ route('goals.outcome', $goal) }}">Edit the outcome</a>
                        @endif
                    @endif
                </div>
            </div>
        @endif
    </section>

    <x-card title="Profile">
        @if ($skillCount === 0)
            <p>Your profile has no skills yet. Import a CV or add your skills to get started.</p>
            @if (Route::has('profile.import'))
                <p><a class="btn btn-secondary" href="{{ route('profile.import') }}">Import a CV</a></p>
            @endif
        @else
            <p>{{ $skillCount }} {{ Str::plural('skill', $skillCount) }} in your profile.</p>
            @if ($topKnownSkillLabels !== [])
                <ul class="known-skills" aria-label="Skills you know">
                    @foreach ($topKnownSkillLabels as $label)
                        <li class="pill badge badge-muted">{{ $label }}</li>
                    @endforeach
                </ul>
            @endif
            @if ($learner->experience_summary)
                <p class="muted summary-preview">{{ Str::limit($learner->experience_summary, 160) }}</p>
            @endif
            @if (Route::has('profile.show'))
                <p><a class="btn btn-secondary" href="{{ route('profile.show') }}">View profile</a></p>
            @endif
        @endif
    </x-card>
@endsection
