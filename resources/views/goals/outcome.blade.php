@extends('layouts.app')

@section('title', 'Your outcome')

@push('styles')
<style>
    .original-goal {
        white-space: pre-line;
    }

    .skill-picker {
        max-height: 20rem;
        overflow-y: auto;
        border: 1px solid var(--color-border);
        border-radius: var(--radius);
        padding: 0.5rem 0.75rem;
    }

    .skill-picker label {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        font-weight: 400;
    }

    .skill-picker input {
        width: auto;
    }
</style>
@endpush

@section('content')
    <h1>Your outcome</h1>

    @if ($isUnavailable)
        <x-alert type="warning">The AI assistant is unavailable. Your text is kept: write the outcome and choose the skills yourself.</x-alert>
    @endif

    <x-card title="Your original goal">
        <p class="original-goal">{{ $goal->raw_input }}</p>
    </x-card>

    <x-card title="What you will be able to show">
        <form method="POST" action="{{ route('goals.outcome.update', $goal) }}" class="stack">
            @csrf
            @method('PUT')

            @if ($isBasicSuggestion)
                <p><x-badge tone="warning">Basic suggestion (LLM unavailable)</x-badge></p>
            @endif

            <div class="form-field">
                <label for="outcome">Outcome</label>
                <span class="muted">One result you can demonstrate, in up to 500 characters.</span>
                <textarea id="outcome" name="outcome" rows="3" maxlength="500" required>{{ old('outcome', $goal->agreed_outcome) }}</textarea>
            </div>

            <div class="form-field">
                <label for="scope_notes">Scope notes (optional)</label>
                <textarea id="scope_notes" name="scope_notes" rows="2" maxlength="2000">{{ old('scope_notes', $goal->scope_notes) }}</textarea>
            </div>

            <div>
                <h3>Selected skills</h3>
                @if ($selectedSkills->isEmpty())
                    <p class="muted">No skills selected.</p>
                @else
                    <ul>
                        @foreach ($selectedSkills as $requirement)
                            <li>{{ $requirement->skill?->name ?? $requirement->custom_skill_name }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>

            @if ($canPickSkills)
                @php
                    $checkedIds = old('choose_skills')
                        ? array_map('intval', (array) old('target_skill_ids', []))
                        : $selectedSkills->pluck('skill_id')->all();
                @endphp
                <fieldset class="form-field">
                    <legend>Choose the skills you want to learn</legend>
                    <input type="hidden" name="choose_skills" value="1">
                    <div class="skill-picker">
                        @foreach ($skills as $skill)
                            <label>
                                <input type="checkbox" name="target_skill_ids[]" value="{{ $skill->id }}" @checked(in_array($skill->id, $checkedIds, true))>
                                {{ $skill->name }}
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @endif

            <div>
                <button type="submit" class="btn btn-primary">Save outcome</button>
            </div>
        </form>
    </x-card>
@endsection
