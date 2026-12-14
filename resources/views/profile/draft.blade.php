@extends('layouts.app')

@section('title', 'Review your profile')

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
    <h1>Review your profile</h1>
    <p class="muted">Correct anything that is wrong. A level you do not know can stay Unknown.</p>

    @if ($usedFallback)
        <x-alert type="info">Skills were matched without the AI assistant.</x-alert>
    @endif

    <form method="POST" action="{{ route('profile.draft.confirm') }}" class="stack">
        @csrf
        <input type="hidden" name="draft_token" value="{{ $token }}">
        {{-- Pressing Enter in a field uses the first submit button: it must save, not confirm. --}}
        <button type="submit" name="_method" value="PUT" formaction="{{ route('profile.draft.update') }}" class="visually-hidden" tabindex="-1" aria-hidden="true">Save</button>

        <datalist id="catalog-skills">
            @foreach ($catalogNames as $catalogName)
                <option value="{{ $catalogName }}"></option>
            @endforeach
        </datalist>

        @foreach ($rows as $index => $row)
            <section class="step stack profile-skill">
                <h3>
                    {{ $row['name'] }}
                    @if ($row['inCatalog'])
                        <x-badge tone="success">Catalog match</x-badge>
                    @else
                        <x-badge tone="warning">not in catalog</x-badge>
                    @endif
                    @if ($row['isTarget'])
                        <x-badge tone="info">I want to learn this</x-badge>
                    @endif
                </h3>

                <div class="grid">
                    <div class="form-field">
                        <label for="skill-{{ $index }}-name">Skill</label>
                        <input id="skill-{{ $index }}-name" name="skills[{{ $index }}][name]" type="text" maxlength="255" list="catalog-skills" value="{{ old("skills.$index.name", $row['name']) }}">
                    </div>
                    <div class="form-field">
                        <label for="skill-{{ $index }}-level">Level</label>
                        <select id="skill-{{ $index }}-level" name="skills[{{ $index }}][level]">
                            @foreach (\App\Enums\SkillLevel::cases() as $level)
                                <option value="{{ $level->value }}" @selected(old("skills.$index.level", $row['level']) === $level->value)>{{ $level->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <p class="muted">{{ $row['evidence'] === null ? 'No evidence of a level in the CV.' : 'Evidence: '.$row['evidence'] }}</p>

                <label><input type="checkbox" name="skills[{{ $index }}][remove]" value="1" @checked(old("skills.$index.remove"))> Remove</label>
            </section>
        @endforeach

        <x-card title="Add a skill">
            <div class="grid">
                <div class="form-field">
                    <label for="new-skill-name">Skill</label>
                    <input id="new-skill-name" name="new_skill[name]" type="text" maxlength="255" list="catalog-skills" value="{{ old('new_skill.name') }}">
                </div>
                <div class="form-field">
                    <label for="new-skill-level">Level</label>
                    <select id="new-skill-level" name="new_skill[level]">
                        @foreach (\App\Enums\SkillLevel::cases() as $level)
                            <option value="{{ $level->value }}" @selected(old('new_skill.level') === $level->value)>{{ $level->label() }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div>
                <button type="submit" class="btn btn-secondary" name="_method" value="PUT" formaction="{{ route('profile.draft.update') }}">Add</button>
            </div>
        </x-card>

        <x-card title="Experience">
            <div class="form-field">
                <label for="experience_summary">Experience notes</label>
                <textarea id="experience_summary" name="experience_summary" rows="6" maxlength="5000">{{ old('experience_summary', $summary) }}</textarea>
            </div>
        </x-card>

        <div class="form-inline">
            <button type="submit" class="btn btn-primary">Continue to goals</button>
            <button type="submit" class="btn btn-secondary" name="_method" value="PUT" formaction="{{ route('profile.draft.update') }}">Save corrections</button>
        </div>
    </form>
@endsection
