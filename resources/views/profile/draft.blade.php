@extends('layouts.app')

@section('title', 'Review your profile')

@push('styles')
<style>
    /* Long unbroken skill names must wrap at 360 px instead of widening the page. */
    .profile-skill,
    .profile-skill h2 {
        min-width: 0;
        overflow-wrap: anywhere;
    }
</style>
@endpush

@section('content')
    @php
        // Old input belongs to one draft version; a newer draft must not show it.
        $reuse = old('draft_token') === $token;
        // A rejected field may be an array; only text can go back into the form.
        $prior = static function (string $key, ?string $default = null) use ($reuse): ?string {
            $value = $reuse ? old($key, $default) : $default;

            return is_string($value) || $value === null ? $value : $default;
        };
    @endphp

    <div class="page-header">
        <div>
            <h1>Review your profile</h1>
            <p class="muted">Correct anything that is wrong. A level you do not know can stay Unknown. If you replace a skill, choose its level again: the old suggestion is not carried over.</p>
        </div>
    </div>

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
            <x-card class="profile-skill">
                <h2 class="card-title">
                    {{ $row['name'] }}
                    @if ($row['inCatalog'])
                        <x-badge tone="success">Catalog match</x-badge>
                    @else
                        <x-badge tone="warning">not in catalog</x-badge>
                    @endif
                    @if ($row['isTarget'])
                        <x-badge tone="info">I want to learn this</x-badge>
                    @endif
                </h2>

                <div class="grid">
                    <div class="form-field">
                        <label for="skill-{{ $index }}-name">Skill</label>
                        <input id="skill-{{ $index }}-name" name="skills[{{ $index }}][name]" type="text" maxlength="255" list="catalog-skills" value="{{ $prior("skills.$index.name", $row['name']) }}">
                    </div>
                    <div class="form-field">
                        <label for="skill-{{ $index }}-level">Level</label>
                        <select id="skill-{{ $index }}-level" name="skills[{{ $index }}][level]">
                            @foreach (\App\Enums\SkillLevel::cases() as $level)
                                <option value="{{ $level->value }}" @selected($prior("skills.$index.level", $row['level']) === $level->value)>{{ $level->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <p class="muted">{{ $row['evidence'] === null ? 'No excerpt from the CV is kept for this skill.' : 'Evidence: '.$row['evidence'] }}</p>

                <label><input type="checkbox" name="skills[{{ $index }}][remove]" value="1" @checked($prior("skills.$index.remove"))> Remove</label>
            </x-card>
        @endforeach

        <x-card title="Add a skill">
            <div class="grid">
                <div class="form-field">
                    <label for="new-skill-name">Skill</label>
                    <input id="new-skill-name" name="new_skill[name]" type="text" maxlength="255" list="catalog-skills" value="{{ $prior('new_skill.name') }}">
                </div>
                <div class="form-field">
                    <label for="new-skill-level">Level</label>
                    <select id="new-skill-level" name="new_skill[level]">
                        @foreach (\App\Enums\SkillLevel::cases() as $level)
                            <option value="{{ $level->value }}" @selected($prior('new_skill.level') === $level->value)>{{ $level->label() }}</option>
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
                <textarea id="experience_summary" name="experience_summary" rows="6" maxlength="5000" aria-describedby="experience_summary-help">{{ $prior('experience_summary', $summary) }}</textarea>
                <span id="experience_summary-help" class="muted">A short note on what you have built. Up to 5,000 characters.</span>
            </div>
        </x-card>

        <div class="form-inline">
            <button type="submit" class="btn btn-primary">Continue to goals</button>
            <button type="submit" class="btn btn-secondary" name="_method" value="PUT" formaction="{{ route('profile.draft.update') }}">Save corrections</button>
        </div>
    </form>
@endsection
