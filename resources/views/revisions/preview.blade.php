@extends('layouts.app')

@section('title', $heading)

@push('styles')
<style>
    .diff-list {
        list-style: none;
        padding: 0;
        margin: 0;
        display: grid;
        gap: 0.5rem;
    }

    .diff-list > li > * + * {
        margin-top: 0.25rem;
    }

    .diff-list h4 {
        margin: 0;
        font-size: 0.875rem;
    }
</style>
@endpush

@section('content')
    <div class="hero stack">
        <h1>{{ $heading }}</h1>
        <p><strong>{{ $goal->agreed_outcome ?? $goal->raw_input }}</strong></p>
        <p class="muted">Your path does not change until you apply this revision. Completed exercises keep their credit.</p>
    </div>

    @if ($llmStillUnavailable)
        <x-alert type="warning">
            The LLM is still unavailable, so your path stays a {{ $candidateMode->label() }}. Try Retry personalization later.
        </x-alert>
    @elseif ($llmUnavailable)
        <x-alert type="warning">
            The LLM is unavailable, so this revision uses a {{ $candidateMode->label() }}. Try Retry personalization later.
        </x-alert>
    @endif

    @if ($modeChanges)
        <x-card title="Path type">
            <p>
                <x-badge tone="muted">{{ $currentMode->label() }}</x-badge>
                becomes
                <x-badge tone="info">{{ $candidateMode->label() }}</x-badge>
            </p>
        </x-card>
    @endif

    @if ($gapChanged)
        <x-card title="Skill gap">
            <p class="muted">Applying stores these changes to your skill gap.</p>
            <ul class="diff-gap diff-list">
                @foreach ($gapChanges['added'] as $item)
                    <li>
                        <strong>{{ $item->skillLabel }}</strong>
                        <x-badge tone="info">New</x-badge>
                        {{ $item->status->label() }}
                        @if ($item->evidence !== null)
                            <p class="muted">{{ $item->evidence }}</p>
                        @endif
                    </li>
                @endforeach
                @foreach ($gapChanges['changed'] as $change)
                    <li>
                        <strong>{{ $change['to']->skillLabel }}</strong>
                        @if ($change['from']->status !== $change['to']->status)
                            {{ $change['from']->status->label() }} becomes {{ $change['to']->status->label() }}
                        @else
                            {{ $change['to']->status->label() }}, with an updated reason or evidence
                        @endif
                        @if ($change['to']->evidence !== null)
                            <p class="muted">{{ $change['to']->evidence }}</p>
                        @endif
                    </li>
                @endforeach
                @foreach ($gapChanges['removed'] as $item)
                    <li>
                        <strong>{{ $item->skillLabel }}</strong>
                        No longer part of this goal's skill gap
                    </li>
                @endforeach
            </ul>
        </x-card>
    @endif

    @if ($preview->isEmpty() && ! $modeChanges && ! $gapChanged)
        <x-card title="No changes">
            <p>No changes: your path already matches this goal and skill gap.</p>
        </x-card>
    @endif

    @if ($preview->added !== [])
        <x-card title="Added">
            <ul class="diff-list">
                @foreach ($preview->added as $planned)
                    <li class="diff-added">
                        <strong>{{ $planned->title }}</strong>
                        <span class="muted">({{ $planned->skillLabel }}, {{ $planned->estimatedMinutes }} minutes)</span>
                        <p>{{ $planned->exercise }}</p>
                        <p class="muted">{{ $planned->rationale }}</p>
                    </li>
                @endforeach
            </ul>
        </x-card>
    @endif

    @if ($revisedItems !== [])
        <x-card title="Revised">
            <ul class="diff-list">
                @foreach ($revisedItems as $item)
                    <li class="diff-revised">
                        <strong>{{ $item['replacement']->title }}</strong>
                        <span class="muted">({{ $item['replacement']->skillLabel }}, {{ $item['replacement']->estimatedMinutes }} minutes)</span>
                        @if ($item['returns'])
                            <p>Returns to this goal. Completed credit kept.</p>
                        @elseif ($item['retained'])
                            @php($move = $item['from'] !== null && $item['to'] !== null ? "Moves from step {$item['from']} to step {$item['to']}." : 'Moves to a new place.')
                            <p>{{ $move }} Completed credit kept.</p>
                        @else
                            @if ($item['from'] !== null && $item['to'] !== null && $item['from'] !== $item['to'])
                                <p>Moves from step {{ $item['from'] }} to step {{ $item['to'] }}.</p>
                            @endif
                            @if ($item['textChanged'])
                                @if ($item['step']->title !== $item['replacement']->title)
                                    <p class="muted">Was: {{ $item['step']->title }}</p>
                                @endif
                                <p>{{ $item['replacement']->exercise }}</p>
                                <p class="muted">{{ $item['replacement']->rationale }}</p>
                                @if ($item['instructionsChanged'])
                                    <div class="grid">
                                        @foreach (['old' => ['Old steps', $item['step']->instructionList()], 'new' => ['New steps', $item['replacement']->instructions]] as $version => [$versionLabel, $lines])
                                            <div data-instructions-{{ $version }}>
                                                <h4>{{ $versionLabel }}</h4>
                                                @if ($lines !== [])
                                                    <ol>
                                                        @foreach ($lines as $line)
                                                            <li>{{ $line }}</li>
                                                        @endforeach
                                                    </ol>
                                                @else
                                                    <p class="muted">No step-by-step instructions.</p>
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                                @if ($item['criterionChanged'])
                                    <p>Done when: {{ $item['replacement']->completionCriterion }}</p>
                                    <p class="muted">Was: {{ $item['step']->completion_criterion }}</p>
                                @endif
                                @if ($item['optionalChanged'])
                                    <p>{{ $item['replacement']->isOptional ? 'Now optional.' : 'Now required.' }}</p>
                                @endif
                            @endif
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-card>
    @endif

    @if ($preview->removedStepIds !== [])
        <x-card title="Removed">
            <ul class="diff-list">
                @foreach ($preview->removedStepIds as $stepId)
                    @php($removed = $stepsById->get($stepId))
                    @if ($removed !== null)
                        <li class="diff-removed">
                            <strong>{{ $removed->title }}</strong>
                            <span class="muted">({{ $removed->skill_label }})</span>
                        </li>
                    @endif
                @endforeach
            </ul>
        </x-card>
    @endif

    @if ($preview->retainedCompletedStepIds !== [])
        <x-card title="Retained">
            <ul class="diff-list">
                @foreach ($preview->retainedCompletedStepIds as $stepId)
                    @php($kept = $stepsById->get($stepId))
                    @if ($kept !== null)
                        <li class="diff-retained">
                            <strong>{{ $kept->title }}</strong>
                            <span class="muted">({{ $kept->skill_label }})</span>
                            <x-badge tone="success">Completed</x-badge>
                            <span class="muted">Still counts toward this goal.</span>
                        </li>
                    @endif
                @endforeach
            </ul>
        </x-card>
    @endif

    @if ($canApply)
        <x-card title="Your path after this revision">
            <ol class="revision-after">
                @foreach ($after as $entry)
                    <li>
                        {{ $entry['title'] }}
                        <span class="muted">({{ $entry['minutes'] }} minutes)</span>
                        @if ($entry['completed'])
                            <x-badge tone="success">Completed</x-badge>
                        @elseif ($entry['added'])
                            <x-badge tone="info">New</x-badge>
                        @endif
                        @if ($entry['optional'])
                            <x-badge tone="muted">Optional</x-badge>
                        @endif
                    </li>
                @endforeach
            </ol>
        </x-card>
    @endif

    <div class="form-inline">
        @if ($canApply)
            <form method="POST" action="{{ route('revision.apply', $goal) }}">
                @csrf
                <input type="hidden" name="preview" value="{{ $token }}">
                @if ($source !== null)
                    <input type="hidden" name="source" value="{{ $source }}">
                @endif
                <button type="submit" class="btn btn-primary">Apply this revision</button>
            </form>
        @endif
        <a class="btn btn-secondary" href="{{ route('path.show', $goal) }}">{{ $canApply ? 'Keep my current path' : 'Back to path' }}</a>
    </div>
@endsection
