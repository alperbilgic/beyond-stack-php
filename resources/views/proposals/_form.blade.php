{{--
    Proposes a skill the catalog does not list. Include from any page:
    @include('proposals._form', ['intent' => SkillIntent::Target, 'goal_id' => $goal->id])
    goal_id is optional and only used for a learning target.
--}}
@php
    $isTarget = $intent === \App\Enums\SkillIntent::Target;
    $fieldId = 'proposal-name-'.$intent->value;
    $typedName = old('intent') === $intent->value && is_string(old('name')) ? old('name') : '';
@endphp
<form method="POST" action="{{ route('proposals.store') }}" class="form-inline">
    @csrf
    <input type="hidden" name="intent" value="{{ $intent->value }}">
    @if ($isTarget && ($goal_id ?? null) !== null)
        <input type="hidden" name="goal_id" value="{{ $goal_id }}">
    @endif
    <div class="form-field">
        <label for="{{ $fieldId }}">{{ $isTarget ? 'A skill I want to learn' : 'A skill I already know' }}</label>
        <input type="text" id="{{ $fieldId }}" name="name" value="{{ $typedName }}" maxlength="100" required>
    </div>
    <button type="submit" class="btn btn-secondary">{{ $isTarget ? 'Propose to learn' : 'Propose as known' }}</button>
</form>
