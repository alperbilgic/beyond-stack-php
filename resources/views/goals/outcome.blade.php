@extends('layouts.app')

@section('title', 'Your outcome')

@push('styles')
<style>
    .original-goal {
        white-space: pre-line;
    }

    .skill-pills {
        display: flex;
        flex-wrap: wrap;
        gap: 0.35rem;
        padding: 0;
        list-style: none;
    }

    /* Long unlisted skill names must wrap at 360 px. */
    .skill-pills li {
        min-width: 0;
    }

    .skill-pills .badge {
        white-space: normal;
        overflow-wrap: anywhere;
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
        min-width: 0;
        overflow-wrap: anywhere;
    }

    .skill-picker input {
        width: auto;
    }
</style>
@endpush

@section('content')
    <div class="page-header">
        <div>
            <h1>Your outcome</h1>
            <p class="muted">Agree on the result you will be able to show.</p>
        </div>
    </div>

    @if ($unavailableNotice !== null)
        <x-alert type="warning">{{ $unavailableNotice }}</x-alert>
    @endif

    <x-card title="Your original goal">
        <p class="original-goal">{{ $goal->raw_input }}</p>
    </x-card>

    @if ($isEditable)
        <x-card title="What you will be able to show">
            <form method="POST" action="{{ route('goals.outcome.update', $goal) }}" class="stack">
                @csrf
                @method('PUT')

                @php
                    // A cleared field is flashed back as null and stays empty. A rejected
                    // array cannot be shown, so it falls back to the saved value.
                    $outcomeInput = old('outcome', $goal->agreed_outcome);
                    $outcomeText = $outcomeInput === null || is_string($outcomeInput) ? $outcomeInput : $goal->agreed_outcome;
                    $scopeInput = old('scope_notes', $goal->scope_notes);
                    $scopeText = $scopeInput === null || is_string($scopeInput) ? $scopeInput : $goal->scope_notes;
                @endphp

                @if ($isBasicSuggestion)
                    <p><x-badge tone="warning">Basic suggestion (LLM unavailable)</x-badge></p>
                @endif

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

                <div>
                    <h3>Selected skills</h3>
                    @if ($selectedSkills->isEmpty())
                        <p class="muted">No skills selected.</p>
                    @else
                        <ul class="skill-pills">
                            @foreach ($selectedSkills as $requirement)
                                <li><x-badge tone="primary">{{ $requirement->skill?->name ?? $requirement->custom_skill_name }}</x-badge></li>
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
    @else
        <x-card title="What you will be able to show">
            <p class="muted">This goal is already under way, so its outcome cannot be changed here.</p>
            <p><strong>{{ $goal->agreed_outcome ?? $goal->raw_input }}</strong></p>
            @if ($goal->scope_notes)
                <p>{{ $goal->scope_notes }}</p>
            @endif

            <div>
                <h3>Selected skills</h3>
                @if ($selectedSkills->isEmpty())
                    <p class="muted">No skills selected.</p>
                @else
                    <ul class="skill-pills">
                        @foreach ($selectedSkills as $requirement)
                            <li><x-badge tone="primary">{{ $requirement->skill?->name ?? $requirement->custom_skill_name }}</x-badge></li>
                        @endforeach
                    </ul>
                @endif
            </div>

            <div class="form-inline">
                @if (Route::has('goals.edit'))
                    <a class="btn btn-secondary" href="{{ route('goals.edit', $goal) }}">Edit goal</a>
                @endif
                @if ($hasPath && Route::has('path.show'))
                    <a class="btn btn-secondary" href="{{ route('path.show', $goal) }}">Open path</a>
                @endif
                @if (Route::has('gap.show'))
                    <a class="btn btn-secondary" href="{{ route('gap.show', $goal) }}">Review skill gap</a>
                @endif
            </div>
        </x-card>
    @endif
@endsection
