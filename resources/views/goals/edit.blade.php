@extends('layouts.app')

@section('title', 'Edit goal')

@push('styles')
<style>
    .original-goal {
        white-space: pre-line;
        overflow-wrap: anywhere;
    }
</style>
@endpush

@section('content')
    <div class="page-header">
        <div>
            <h1>Edit goal</h1>
            <p class="muted">Change the outcome, then preview what happens to your path.</p>
        </div>
        @if ($goal->status === \App\Enums\GoalStatus::Completed)
            <x-badge tone="success">Completed</x-badge>
        @else
            <x-badge tone="primary">Under way</x-badge>
        @endif
    </div>

    <x-card title="Your original goal">
        <p class="original-goal">{{ $goal->raw_input }}</p>
    </x-card>

    <x-card title="What you will be able to show">
        <p class="muted">
            Your path already follows this outcome. Saving keeps the new outcome; you then see how the path
            would change and choose whether to apply it. Your path and skill gap change only when you apply.
            Completed exercises keep their credit.
        </p>

        <form method="POST" action="{{ route('goals.update', $goal) }}" class="stack">
            @csrf
            @method('PUT')

            @php
                // A rejected array cannot be shown, so it falls back to the saved value.
                $outcomeInput = old('outcome', $goal->agreed_outcome ?? $goal->raw_input);
                $outcomeText = $outcomeInput === null || is_string($outcomeInput) ? $outcomeInput : $goal->agreed_outcome;
                $scopeInput = old('scope_notes', $goal->scope_notes);
                $scopeText = $scopeInput === null || is_string($scopeInput) ? $scopeInput : $goal->scope_notes;
            @endphp

            <div class="form-field">
                <label for="outcome">Outcome</label>
                <span class="muted">One result you can demonstrate, in up to 500 characters.</span>
                <textarea id="outcome" name="outcome" rows="3" maxlength="500" required>{{ $outcomeText }}</textarea>
            </div>

            <div class="form-field">
                <label for="scope_notes">Scope notes (optional)</label>
                <span class="muted">What to include or leave out.</span>
                <textarea id="scope_notes" name="scope_notes" rows="2" maxlength="2000">{{ $scopeText }}</textarea>
            </div>

            <div class="form-inline">
                <button type="submit" class="btn btn-primary">Save and preview path changes</button>
                @if ($hasPath)
                    <a class="btn btn-secondary" href="{{ route('path.show', $goal) }}">Back to path</a>
                @endif
            </div>
        </form>
    </x-card>
@endsection
