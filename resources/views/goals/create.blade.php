@extends('layouts.app')

@section('title', 'Set a goal')

@push('styles')
<style>
    .skill-list {
        max-height: 24rem;
        overflow-y: auto;
        border: 1px solid var(--color-border);
        border-radius: var(--radius);
        padding: 0 0.75rem;
    }

    .skill-picker-filters input {
        flex: 1 1 12rem;
        min-width: 0;
        padding: 0.5rem;
        border: 1px solid var(--color-border);
        border-radius: var(--radius);
        background: var(--color-surface);
    }

    .skill-picker-filters button[aria-pressed="true"] {
        border-color: var(--color-primary);
        color: var(--color-primary);
    }

    /* The shared .form-inline and narrow-screen .table rules set display, which would beat [hidden]. */
    .skill-picker [hidden] {
        display: none;
    }
</style>
@endpush

@section('content')
    @php
        $catalogIds = array_map('intval', $skills->modelKeys());

        // After a failed catalog submit each group comes back as submitted, so a
        // cleared group stays cleared. Otherwise the saved profile is the default.
        $isRetry = old('goal_form') === 'catalog';
        $restored = static function (string $field) use ($catalogIds): array {
            $input = old($field, []);
            $ids = array_filter(
                is_array($input) ? $input : [],
                static fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id)),
            );

            return array_values(array_intersect($catalogIds, array_map('intval', $ids)));
        };
        $checkedKnown = $isRetry ? $restored('known_skill_ids') : array_values(array_intersect($catalogIds, $profileKnownSkillIds));
        $checkedTarget = $isRetry ? $restored('target_skill_ids') : array_values(array_intersect($catalogIds, $profileTargetSkillIds));
    @endphp

    <h1>Set a goal</h1>

    <x-card title="Pick from the skill catalog">
        <p class="muted">Mark what you already know and what you want to learn. A skill can be both.</p>

        <div class="skill-picker stack" data-skill-picker>
            <p class="muted">
                Unchecking a skill only affects this goal. Edit your saved skills in your
                <a href="{{ route('profile.show') }}">profile</a>.
            </p>

            {{-- Shown by the script below: without JavaScript these controls do nothing. --}}
            <div class="skill-picker-filters form-inline" data-skill-filters hidden>
                <input type="search" data-skill-search placeholder="Filter skills by name..." aria-label="Filter skills by name" autocomplete="off">
                <button type="button" class="btn btn-secondary btn-small" data-skill-filter="all" aria-pressed="true">All</button>
                <button type="button" class="btn btn-secondary btn-small" data-skill-filter="profile" aria-pressed="false">From profile</button>
                <button type="button" class="btn btn-secondary btn-small" data-skill-filter="target" aria-pressed="false">To learn</button>
            </div>

            <p data-skill-counts aria-live="polite">{{ count($checkedKnown) }} known selected · {{ count($checkedTarget) }} to learn</p>

            <form method="POST" action="{{ route('goals.store-skills') }}" class="stack">
                @csrf
                <input type="hidden" name="goal_form" value="catalog">
                <div class="skill-list">
                    <table class="table">
                        <thead>
                            <tr>
                                <th scope="col">Skill</th>
                                <th scope="col">Already known</th>
                                <th scope="col">To learn</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($skills as $skill)
                                @php($fromProfile = in_array((int) $skill->id, $profileSkillIds, true))
                                <tr data-skill-row data-skill-name="{{ $skill->name }}" @if ($fromProfile) data-from-profile @endif>
                                    <td>
                                        <strong>{{ $skill->name }}</strong>
                                        @if ($fromProfile)
                                            <x-badge tone="info">From profile</x-badge>
                                        @endif
                                    </td>
                                    <td>
                                        <label>
                                            <input type="checkbox" name="known_skill_ids[]" value="{{ $skill->id }}" @checked(in_array((int) $skill->id, $checkedKnown, true))>
                                            {{ \App\Enums\SkillIntent::Known->label() }}
                                            <span class="visually-hidden">: {{ $skill->name }}</span>
                                        </label>
                                    </td>
                                    <td>
                                        <label>
                                            <input type="checkbox" name="target_skill_ids[]" value="{{ $skill->id }}" @checked(in_array((int) $skill->id, $checkedTarget, true))>
                                            {{ \App\Enums\SkillIntent::Target->label() }}
                                            <span class="visually-hidden">: {{ $skill->name }}</span>
                                        </label>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="muted" data-skill-empty role="status" hidden>No skills match your filter.</p>
                <div>
                    <button type="submit" class="btn btn-primary">Choose skills I want to learn</button>
                </div>
            </form>
        </div>
    </x-card>

    <x-card title="Or say it in your own words">
        <form method="POST" action="{{ route('goals.store-description') }}" class="stack">
            @csrf
            <div class="form-field">
                <label for="description">A role, a project or a new stack</label>
                <textarea id="description" name="description" rows="3" maxlength="2000" required>{{ is_string(old('description')) ? old('description') : '' }}</textarea>
            </div>
            <div>
                <button type="submit" class="btn btn-secondary">Describe my goal</button>
            </div>
        </form>
    </x-card>

    <script>
        (() => {
            const picker = document.querySelector('[data-skill-picker]');
            const search = picker.querySelector('[data-skill-search]');
            const buttons = picker.querySelectorAll('[data-skill-filter]');
            const rows = picker.querySelectorAll('[data-skill-row]');
            let filter = 'all';

            const count = (field) => picker.querySelectorAll(`input[name="${field}"]:checked`).length;
            const updateCounts = () => {
                picker.querySelector('[data-skill-counts]').textContent =
                    `${count('known_skill_ids[]')} known selected · ${count('target_skill_ids[]')} to learn`;
            };

            // Rows are only hidden, never removed, so a filtered-out selection is still submitted.
            const applyFilter = () => {
                const term = search.value.trim().toLowerCase();
                let shown = 0;

                rows.forEach((row) => {
                    const matches = row.dataset.skillName.toLowerCase().includes(term)
                        && (filter !== 'profile' || row.hasAttribute('data-from-profile'))
                        && (filter !== 'target' || row.querySelector('input[name="target_skill_ids[]"]').checked);

                    row.hidden = !matches;
                    shown += matches ? 1 : 0;
                });

                picker.querySelector('[data-skill-empty]').hidden = shown > 0;
            };

            search.addEventListener('input', applyFilter);
            buttons.forEach((button) => button.addEventListener('click', () => {
                filter = button.dataset.skillFilter;
                buttons.forEach((other) => other.setAttribute('aria-pressed', String(other === button)));
                applyFilter();
            }));
            picker.addEventListener('change', (event) => {
                updateCounts();

                // The To learn view lists the checked boxes, so it follows each change to them.
                if (event.target.name === 'target_skill_ids[]') {
                    applyFilter();
                }
            });

            // The browser may restore the search text and the boxes when the learner comes back.
            window.addEventListener('pageshow', () => {
                updateCounts();
                applyFilter();
            });

            picker.querySelector('[data-skill-filters]').hidden = false;
        })();
    </script>
@endsection
