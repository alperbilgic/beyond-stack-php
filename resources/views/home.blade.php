@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
    <h1>Welcome, {{ $learner->display_name }}</h1>

    <div class="grid">
        <x-card title="Profile">
            @if ($skillCount === 0)
                <p>Your profile has no skills yet. Import a CV or add your skills to get started.</p>
                @if (Route::has('profile.import'))
                    <p><a class="btn btn-primary" href="{{ route('profile.import') }}">Import a CV</a></p>
                @endif
            @else
                <p>{{ $skillCount }} {{ Str::plural('skill', $skillCount) }} in your profile.</p>
                @if ($learner->experience_summary)
                    <p class="muted">{{ $learner->experience_summary }}</p>
                @endif
                @if (Route::has('profile.show'))
                    <p><a class="btn btn-secondary" href="{{ route('profile.show') }}">View profile</a></p>
                @endif
            @endif
        </x-card>

        <x-card title="Goal">
            @if ($goal === null)
                <p>You have no goal yet. Pick skills to learn or describe what you want to build.</p>
                @if (Route::has('goals.create'))
                    <p><a class="btn btn-primary" href="{{ route('goals.create') }}">Set a goal</a></p>
                @endif
            @else
                <p><strong>{{ $goal->agreed_outcome ?: $goal->raw_input }}</strong></p>
                <p><x-badge tone="info">{{ ucfirst($goal->status->value) }}</x-badge></p>
            @endif
        </x-card>

        <x-card title="Next exercise">
            @if ($nextStep !== null)
                <div class="step step-next">
                    <p><strong>{{ $nextStep->title }}</strong></p>
                    <p>{{ $nextStep->exercise }}</p>
                    <p class="muted">{{ $nextStep->estimated_minutes }} minutes · {{ $nextStep->skill_label }}</p>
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
            @if ($goal !== null && $path !== null && Route::has('path.show'))
                <p><a class="btn btn-secondary" href="{{ route('path.show', $goal) }}">Open path</a></p>
            @endif
        </x-card>
    </div>
@endsection
