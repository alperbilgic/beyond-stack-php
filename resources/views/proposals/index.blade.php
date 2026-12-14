@extends('layouts.app')

@section('title', 'Proposed skills')

@push('styles')
<style>
    /* Long unbroken skill names must wrap at 360 px instead of widening the page. */
    .proposal,
    .proposal h2,
    .proposal .btn-link {
        min-width: 0;
        overflow-wrap: anywhere;
    }

    .proposal .btn-link {
        text-align: left;
    }
</style>
@endpush

@section('content')
    <div class="page-header">
        <div>
            <h1>Your proposed skills</h1>
            <p class="muted">Track what a reviewer decided about each skill.</p>
        </div>
        <a class="btn btn-secondary" href="{{ route('review.index') }}">Review queue</a>
    </div>

    @forelse ($proposals as $proposal)
        @php
            [$statusLabel, $tone] = match ($proposal->status) {
                \App\Enums\ProposalStatus::Pending => ['Waiting for review', 'info'],
                \App\Enums\ProposalStatus::Approved => ['Approved', 'success'],
                \App\Enums\ProposalStatus::Matched => ['Matched', 'success'],
                \App\Enums\ProposalStatus::Declined => ['Declined', 'warning'],
            };
            $isOpen = in_array($proposal->status, [\App\Enums\ProposalStatus::Pending, \App\Enums\ProposalStatus::Declined], true);
        @endphp
        <x-card class="proposal">
            <h2 class="card-title">
                {{ $proposal->proposed_name }}
                <x-badge :tone="$tone">{{ $statusLabel }}</x-badge>
            </h2>
            <p><x-badge tone="muted">{{ $proposal->intent->label() }}</x-badge></p>

            @if ($proposal->resolvedSkill !== null)
                <p>Catalog skill: {{ $proposal->resolvedSkill->name }}</p>
            @endif

            @if ($proposal->status === \App\Enums\ProposalStatus::Declined)
                <p><strong>Reviewer's reason:</strong> {{ $proposal->reviewer_reason }}</p>
                <p class="muted">The skill stays private to you. Rename or remove it, or propose it again to send it back to review.</p>
            @endif

            @foreach ($previewGoals[$proposal->id] as $goal)
                <p>
                    <a class="btn btn-secondary" href="{{ route('revision.preview', ['goal' => $goal, 'source' => 'review']) }}">Preview path changes</a>
                    <span class="muted">{{ $goal->agreed_outcome ?? $goal->raw_input }}</span>
                </p>
            @endforeach

            @if ($isOpen)
                <form method="POST" action="{{ route('proposals.update', $proposal) }}" class="form-inline">
                    @csrf
                    @method('PATCH')
                    <div class="form-field">
                        <label for="rename-{{ $proposal->id }}">New name</label>
                        <input type="text" id="rename-{{ $proposal->id }}" name="name" value="{{ $proposal->proposed_name }}" maxlength="100" required>
                    </div>
                    <button type="submit" class="btn btn-secondary">Rename</button>
                </form>

                <form method="POST" action="{{ route('proposals.destroy', $proposal) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-link">Remove {{ $proposal->proposed_name }}</button>
                </form>
            @endif
        </x-card>
    @empty
        <p>You have not proposed any skills yet.</p>
    @endforelse

    <x-card title="Propose an unlisted skill">
        <p class="muted">For a skill the catalog does not list. You can use it right away; a reviewer decides whether it joins the catalog.</p>

        @if ($currentGoal !== null)
            <p>A skill to learn is added to your goal: <strong>{{ $currentGoal->agreed_outcome ?? $currentGoal->raw_input }}</strong></p>
        @else
            <p><a class="btn-link" href="{{ route('goals.create') }}">Set a goal</a> first to practise a proposed skill, then propose it here.</p>
        @endif

        @include('proposals._form', ['intent' => \App\Enums\SkillIntent::Target, 'goal_id' => $currentGoal?->id])
        @include('proposals._form', ['intent' => \App\Enums\SkillIntent::Known])
    </x-card>
@endsection
