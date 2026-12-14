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
</style>
@endpush

@section('content')
    <h1>Set a goal</h1>

    <x-card title="Pick from the skill catalog">
        <p class="muted">Mark what you already know and what you want to learn. A skill can be both.</p>

        <form method="POST" action="{{ route('goals.store-skills') }}" class="stack">
            @csrf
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
                            <tr>
                                <td><strong>{{ $skill->name }}</strong></td>
                                <td>
                                    <label>
                                        <input type="checkbox" name="known_skill_ids[]" value="{{ $skill->id }}" @checked(in_array((string) $skill->id, (array) old('known_skill_ids', []), true))>
                                        {{ \App\Enums\SkillIntent::Known->label() }}
                                        <span class="visually-hidden">: {{ $skill->name }}</span>
                                    </label>
                                </td>
                                <td>
                                    <label>
                                        <input type="checkbox" name="target_skill_ids[]" value="{{ $skill->id }}" @checked(in_array((string) $skill->id, (array) old('target_skill_ids', []), true))>
                                        {{ \App\Enums\SkillIntent::Target->label() }}
                                        <span class="visually-hidden">: {{ $skill->name }}</span>
                                    </label>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div>
                <button type="submit" class="btn btn-primary">Choose skills I want to learn</button>
            </div>
        </form>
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
@endsection
