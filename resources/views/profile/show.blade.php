@extends('layouts.app')

@section('title', 'Profile')

@push('styles')
<style>
    /* Long unbroken skill names must wrap at 360 px instead of widening the page. */
    .profile-skill,
    .profile-skill h3 {
        min-width: 0;
        overflow-wrap: anywhere;
    }
</style>
@endpush

@section('content')
    <h1>Profile of {{ $learner->display_name }}</h1>

    @if ($learner->experience_summary)
        <p>{{ $learner->experience_summary }}</p>
    @endif

    <p><a class="btn btn-secondary" href="{{ route('profile.import') }}">Import a CV</a></p>

    @if ($skills->isEmpty())
        <p>Your profile has no skills yet. Add one below or import a CV.</p>
    @endif

    @foreach ($skills as $skill)
        <section class="step stack profile-skill">
            <h3>
                {{ $skill->label() }}
                @if ($skill->skill_id === null)
                    <x-badge tone="warning">not in catalog</x-badge>
                @endif
            </h3>

            <form method="POST" action="{{ route('profile.skills.update', $skill) }}" class="stack">
                @csrf
                @method('PUT')
                <div class="grid">
                    <div class="form-field">
                        <label for="skill-{{ $skill->id }}-intent">Intent</label>
                        <select id="skill-{{ $skill->id }}-intent" name="intent">
                            @foreach (\App\Enums\SkillIntent::cases() as $intent)
                                <option value="{{ $intent->value }}" @selected($skill->intent === $intent)>{{ $intent->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="skill-{{ $skill->id }}-level">Level</label>
                        <select id="skill-{{ $skill->id }}-level" name="level">
                            @foreach (\App\Enums\SkillLevel::cases() as $level)
                                <option value="{{ $level->value }}" @selected($skill->level === $level)>{{ $level->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="form-field">
                    <label for="skill-{{ $skill->id }}-evidence">Evidence</label>
                    <textarea id="skill-{{ $skill->id }}-evidence" name="evidence_note" rows="2" maxlength="5000">{{ $skill->evidence_note }}</textarea>
                </div>
                <div><button type="submit" class="btn btn-secondary">Save {{ $skill->label() }}</button></div>
            </form>

            <form method="POST" action="{{ route('profile.skills.destroy', $skill) }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-link">Remove {{ $skill->label() }}</button>
            </form>
        </section>
    @endforeach

    <x-card title="Add a skill">
        <form method="POST" action="{{ route('profile.skills.store') }}" class="stack">
            @csrf
            <div class="grid">
                <div class="form-field">
                    <label for="skill_id">Skill</label>
                    <select id="skill_id" name="skill_id">
                        @foreach ($catalog as $option)
                            <option value="{{ $option->id }}" @selected((string) old('skill_id') === (string) $option->id)>{{ $option->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-field">
                    <label for="intent">Intent</label>
                    <select id="intent" name="intent">
                        @foreach (\App\Enums\SkillIntent::cases() as $intent)
                            <option value="{{ $intent->value }}" @selected(old('intent') === $intent->value)>{{ $intent->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-field">
                    <label for="level">Level</label>
                    <select id="level" name="level">
                        @foreach (\App\Enums\SkillLevel::cases() as $level)
                            <option value="{{ $level->value }}" @selected(old('level') === $level->value)>{{ $level->label() }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="form-field">
                <label for="evidence_note">Evidence (optional)</label>
                <textarea id="evidence_note" name="evidence_note" rows="2" maxlength="5000"></textarea>
            </div>
            <div><button type="submit" class="btn btn-primary">Add skill</button></div>
        </form>
    </x-card>
@endsection
