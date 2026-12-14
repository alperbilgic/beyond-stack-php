@extends('layouts.app')

@section('title', 'Skill gap')

@push('styles')
<style>
    .gap-item-header {
        display: flex;
        flex-wrap: wrap;
        align-items: baseline;
        gap: 0.5rem 0.75rem;
    }

    .gap-item-header h3 {
        margin: 0;
        min-width: 0;
        overflow-wrap: anywhere;
    }

    .gap-details {
        display: grid;
        gap: 0.25rem;
        margin: 0;
    }

    .gap-details dt {
        font-weight: 600;
        color: var(--color-muted);
        font-size: 0.875rem;
    }

    .gap-details dd {
        margin: 0 0 0.5rem;
    }

    .gap-outcome {
        font-size: 1.125rem;
        white-space: pre-line;
        overflow-wrap: anywhere;
    }

    .gap-correction summary {
        cursor: pointer;
    }

    .gap-compact .gap-item {
        padding-block: 0.6rem;
        gap: 0.5rem;
        font-size: 0.925rem;
    }

    .gap-compact .gap-details dd {
        margin-bottom: 0.25rem;
    }
</style>
@endpush

@section('content')
    @php
        $inScopeItems = collect($report->items)->reject(fn ($item) => $item->status === \App\Enums\GapStatus::Excluded);
        $capabilityCount = $inScopeItems->count();
        $skillCount = $inScopeItems->pluck('skillLabel')->unique()->count();
        $sections = [
            ['id' => 'gap-to-practice', 'title' => 'To practice', 'status' => \App\Enums\GapStatus::NeedsPractice, 'compact' => false],
            ['id' => 'gap-needs-clarification', 'title' => 'Needs clarification', 'status' => \App\Enums\GapStatus::Uncertain, 'compact' => false],
            ['id' => 'gap-covered', 'title' => 'Already covered (fast-tracked)', 'status' => \App\Enums\GapStatus::CarriesOver, 'compact' => true],
            ['id' => 'gap-out-of-scope', 'title' => 'Out of scope', 'status' => \App\Enums\GapStatus::Excluded, 'compact' => true],
        ];
    @endphp

    <div class="page-header">
        <h1>Your skill gap</h1>
    </div>

    <section class="hero stack" id="learning-target-summary" aria-labelledby="learning-target-heading">
        <h2 id="learning-target-heading">Your outcome</h2>
        @if ($outcome !== null)
            <p class="gap-outcome"><strong>{{ $outcome }}</strong></p>
        @else
            <p>This goal has no outcome yet. Write the result you want to be able to show.</p>
        @endif
        @if ($goal->scope_notes)
            <p>{{ $goal->scope_notes }}</p>
        @endif
        @if ($capabilityCount > 0)
            <p class="form-inline num">
                <x-badge tone="primary">{{ $capabilityCount }} {{ \Illuminate\Support\Str::plural('capability', $capabilityCount) }}</x-badge>
                <x-badge tone="primary">{{ $skillCount }} {{ \Illuminate\Support\Str::plural('skill', $skillCount) }}</x-badge>
            </p>
        @elseif ($report->items === [])
            <p class="muted">No requirements yet. Write or edit the outcome to see what it takes.</p>
        @endif
        @if ($essentialWarnings !== [])
            <p><a href="#gap-out-of-scope">An essential skill is out of scope. Review it</a></p>
        @endif
        <p class="muted">Your original goal: {{ $goal->raw_input }}</p>
        <p><a class="btn-link" href="{{ route('goals.outcome', $goal) }}">{{ $outcome !== null ? 'Edit the outcome' : 'Write the outcome' }}</a></p>
    </section>

    @if ($showUnavailableNotice)
        <x-alert type="warning">
            The AI assistant is unavailable. Your text is kept: write the outcome and choose the skills yourself.
            <a href="{{ route('goals.outcome', $goal) }}">Edit the outcome and skills</a>
        </x-alert>
    @endif

    @if ($showCoverage)
        <x-card title="Your profile already covers this outcome">
            <p>Your experience already shows everything this outcome needs:</p>
            <ul>
                @foreach ($report->coverageEvidence as $line)
                    <li>{{ $line }}</li>
                @endforeach
            </ul>
            <p><a class="btn btn-secondary" href="{{ route('goals.outcome', $goal) }}">Refine the goal</a> to stretch it further.</p>
        </x-card>
    @endif

    @foreach ($sections as $section)
        @php $sectionItems = array_filter($report->items, fn ($item) => $item->status === $section['status']); @endphp
        @continue($sectionItems === [])

        <x-card :title="$section['title']" :id="$section['id']" :class="$section['compact'] ? 'gap-compact' : ''">
            @if ($section['status'] === \App\Enums\GapStatus::Excluded)
                @foreach ($essentialWarnings as $warning)
                    <x-alert type="warning">
                        <div class="stack">
                            @if ($warning['part'] !== null)
                                <p>{{ $warning['item']->skillLabel }} is essential to your outcome. Leaving it out affects this part of it: “{{ $warning['part'] }}”.</p>
                            @else
                                <p>{{ $warning['item']->skillLabel }} is essential to your outcome. Without it, you cannot show the outcome as written.</p>
                            @endif
                            <p>Narrow the outcome to what you still want to show, or restore the skill.</p>

                            <form method="POST" action="{{ route('gap.narrow', $goal) }}" class="stack">
                                @csrf
                                <div class="form-field">
                                    <label for="narrow-{{ $warning['item']->requirementId }}">Narrower outcome</label>
                                    <textarea id="narrow-{{ $warning['item']->requirementId }}" name="outcome" rows="2" maxlength="500" required>{{ $outcome }}</textarea>
                                </div>
                                <div class="form-inline">
                                    <button type="submit" class="btn btn-secondary">Narrow the outcome</button>
                                </div>
                            </form>

                            @if ($warning['item']->requirementId !== null)
                                <form method="POST" action="{{ route('gap.restore', [$goal, $warning['item']->requirementId]) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-secondary">Restore {{ $warning['item']->skillLabel }}</button>
                                </form>
                            @endif
                        </div>
                    </x-alert>
                @endforeach
            @endif

            @foreach ($sectionItems as $item)
                @php
                    $inScope = $item->status !== \App\Enums\GapStatus::Excluded;
                    $tone = match ($item->status) {
                        \App\Enums\GapStatus::CarriesOver => 'success',
                        \App\Enums\GapStatus::NeedsPractice => 'warning',
                        \App\Enums\GapStatus::Uncertain => 'info',
                        \App\Enums\GapStatus::Excluded => 'muted',
                    };
                    $question = $item->clarificationQuestion
                        ?? ($item->capabilityKey === $questionKey ? \App\Services\Gap\GapService::CLARIFICATION_QUESTION : null);
                @endphp
                <article class="gap-item step stack" id="requirement-{{ $item->requirementId }}">
                    <div class="gap-item-header">
                        <h3>{{ $item->skillLabel }}</h3>
                        <x-badge :tone="$tone">{{ $item->status->label() }}</x-badge>
                        @if ($item->isEssential)
                            <x-badge tone="info">Essential</x-badge>
                        @endif
                    </div>

                    <dl class="gap-details">
                        <dt>Expected performance</dt>
                        <dd>{{ $item->requiredLevel->label() }}</dd>
                        <dt>Why the outcome needs it</dt>
                        <dd>{{ $item->reason }}</dd>
                        @if ($inScope && $item->status === \App\Enums\GapStatus::CarriesOver && ($item->skipReason ?? $item->evidence) !== null)
                            <dt>Why it carries over</dt>
                            <dd>{{ $item->skipReason ?? $item->evidence }}</dd>
                        @elseif ($inScope && $item->evidence !== null)
                            <dt>Your evidence</dt>
                            <dd>{{ $item->evidence }}</dd>
                        @endif
                    </dl>

                    @if (! $item->hasCatalogRelationships)
                        <p class="muted">This skill has no catalog relationships yet. Exercises are based on your stated outcome.</p>
                    @endif

                    @if ($inScope && $item->requirementId !== null)
                        @if ($item->status === \App\Enums\GapStatus::Uncertain && $question !== null)
                            <form method="POST" action="{{ route('gap.clarify', [$goal, $item->requirementId]) }}" class="callout stack">
                                @csrf
                                <p><strong>{{ $question }}</strong></p>
                                @if ($item->clarificationAnswer === \App\Services\Gap\GapService::ANSWER_SKIPPED)
                                    <p class="muted">You skipped this question, so your path starts with an optional introductory exercise.</p>
                                @endif
                                <div class="form-inline">
                                    <button type="submit" class="btn btn-secondary" name="answer" value="yes">Yes</button>
                                    <button type="submit" class="btn btn-secondary" name="answer" value="no">No</button>
                                    <button type="submit" class="btn btn-link" name="answer" value="skip">Skip: start with an optional introductory exercise</button>
                                </div>
                            </form>
                        @endif

                        @php $isCarried = $item->status === \App\Enums\GapStatus::CarriesOver; @endphp
                        @if ($isCarried || $item->skillId !== null)
                            <details class="gap-correction">
                                <summary>{{ $isCarried ? 'Not right? Correct it' : 'I already know this' }}</summary>
                                <div class="stack">
                                    @if ($isCarried && $question !== null)
                                        <form method="POST" action="{{ route('gap.clarify', [$goal, $item->requirementId]) }}" class="form-inline">
                                            @csrf
                                            <span>{{ $question }}</span>
                                            <button type="submit" class="btn btn-secondary" name="answer" value="yes">Yes</button>
                                            <button type="submit" class="btn btn-secondary" name="answer" value="no">No</button>
                                        </form>
                                    @endif
                                    @if ($item->skillId !== null)
                                        <form method="POST" action="{{ route('gap.known', $goal) }}" class="form-inline">
                                            @csrf
                                            <input type="hidden" name="skill_id" value="{{ $item->skillId }}">
                                            <div class="form-field">
                                                <label for="known-level-{{ $item->requirementId }}">My {{ $item->skillLabel }} level</label>
                                                <select id="known-level-{{ $item->requirementId }}" name="level">
                                                    @foreach (\App\Enums\SkillLevel::cases() as $level)
                                                        <option value="{{ $level->value }}" @selected($level === $item->requiredLevel)>{{ $level->label() }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <button type="submit" class="btn btn-secondary">Update my profile</button>
                                        </form>
                                    @endif
                                </div>
                            </details>
                        @endif

                        <form method="POST" action="{{ route('gap.exclude', [$goal, $item->requirementId]) }}">
                            @csrf
                            <button type="submit" class="btn btn-link">Out of scope for this goal</button>
                        </form>
                    @elseif ($item->requirementId !== null)
                        <form method="POST" action="{{ route('gap.restore', [$goal, $item->requirementId]) }}">
                            @csrf
                            <button type="submit" class="btn btn-secondary">Restore</button>
                        </form>
                    @endif
                </article>
            @endforeach
        </x-card>
    @endforeach

    <x-card title="Also learn">
        <form method="POST" action="{{ route('gap.targets.store', $goal) }}" class="form-inline">
            @csrf
            <div class="form-field">
                <label for="also-learn">Skill to add to this goal</label>
                <select id="also-learn" name="skill_id" required>
                    @foreach ($skills as $skill)
                        <option value="{{ $skill->id }}">{{ $skill->name }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="btn btn-secondary">Also learn this</button>
        </form>
    </x-card>

    <div class="form-inline">
        @if ($outcome !== null)
            <form method="POST" action="{{ route('path.build', $goal) }}">
                @csrf
                <button type="submit" class="btn btn-primary">Build my path</button>
            </form>
        @else
            <a class="btn btn-secondary" href="{{ route('goals.outcome', $goal) }}">Write the outcome first</a>
        @endif
        @if ($hasPath && Route::has('path.show'))
            <a class="btn btn-secondary" href="{{ route('path.show', $goal) }}">Open path</a>
        @endif
    </div>
@endsection
