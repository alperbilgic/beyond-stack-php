@extends('layouts.app')

@section('title', 'Review queue')

@push('styles')
<style>
    /* Long unbroken skill names must wrap at 360 px instead of widening the page. */
    .proposal,
    .proposal h2 {
        min-width: 0;
        overflow-wrap: anywhere;
    }

    .proposal select {
        max-width: 100%;
    }

    .proposal .form-inline {
        align-items: flex-end;
    }

    .proposal .form-field {
        flex: 1 1 16rem;
        min-width: 0;
    }
</style>
@endpush

@section('content')
    <div class="page-header">
        <div>
            <h1>Review queue</h1>
            <p class="muted">Decide whether each proposed skill joins the catalog.</p>
        </div>
        @if ($hasLearner)
            <a class="btn btn-secondary" href="{{ route('proposals.index') }}">Your proposed skills</a>
        @endif
    </div>

    @forelse ($proposals as $proposal)
        <x-card class="proposal">
            <h2 class="card-title">{{ $proposal->proposed_name }}</h2>
            <p class="muted">
                Proposed by {{ $proposal->learner->display_name }}
                <x-badge tone="info">{{ $proposal->intent->label() }}</x-badge>
            </p>

            <form method="POST" action="{{ route('review.approve', $proposal) }}">
                @csrf
                <input type="hidden" name="proposed_name" value="{{ $proposal->proposed_name }}">
                <input type="hidden" name="review_version" value="{{ $proposal->review_version }}">
                <button type="submit" class="btn btn-primary">Approve as a new skill</button>
            </form>

            <form method="POST" action="{{ route('review.match', $proposal) }}" class="form-inline">
                @csrf
                <input type="hidden" name="proposed_name" value="{{ $proposal->proposed_name }}">
                <input type="hidden" name="review_version" value="{{ $proposal->review_version }}">
                <div class="form-field">
                    <label for="match-{{ $proposal->id }}">Existing catalog skill</label>
                    <select id="match-{{ $proposal->id }}" name="skill_id" required>
                        <option value="">Choose a skill</option>
                        @foreach ($skills as $skill)
                            <option value="{{ $skill->id }}">{{ $skill->name }}</option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="btn btn-secondary">Match</button>
            </form>

            <form method="POST" action="{{ route('review.decline', $proposal) }}" class="form-inline">
                @csrf
                <input type="hidden" name="proposed_name" value="{{ $proposal->proposed_name }}">
                <input type="hidden" name="review_version" value="{{ $proposal->review_version }}">
                <div class="form-field">
                    <label for="reason-{{ $proposal->id }}">Reason for declining</label>
                    <input type="text" id="reason-{{ $proposal->id }}" name="reason" maxlength="500" required>
                </div>
                <button type="submit" class="btn btn-secondary">Decline</button>
            </form>
        </x-card>
    @empty
        <p>No proposals are waiting for review.</p>
    @endforelse
@endsection
