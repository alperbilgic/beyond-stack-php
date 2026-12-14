@if ($focus->stepId !== null && $nextStep !== null)
    @if ($focus->returningAfterGap)
        <x-alert type="info">
            <strong>Welcome back: your next exercise is ready.</strong>
            <span>Your completed steps are intact, with no reset or missed-day penalty.</span>
        </x-alert>
    @endif

    @if ($focus->parts > 1)
        <x-card title="Today's focus">
            <div class="form-inline num">
                <strong>{{ "Today's {$focus->minutes}-minute focus: part {$focus->part} of {$focus->parts}" }}</strong>
                <x-badge tone="info">{{ $focus->minutes }} of {{ $nextStep->estimated_minutes }} minutes</x-badge>
            </div>
            <p class="muted">
                Work for {{ $focus->minutes }} minutes on <strong>{{ $nextStep->title }}</strong>. A part is a focus slice within the same step and does not mark the step complete on its own.
            </p>
            <dl class="step-details callout">
                <div>
                    <dt>Agreed outcome</dt>
                    <dd>{{ $outcomeText }}</dd>
                </div>
                <div>
                    <dt>Completion criterion</dt>
                    <dd>{{ $nextStep->completion_criterion }}</dd>
                </div>
            </dl>
        </x-card>
    @elseif ($learner->daily_budget_minutes !== null)
        <p class="muted">
            Fits within your {{ $learner->daily_budget_minutes }}-minute daily budget ({{ $focus->minutes }} minutes — full exercise below).
        </p>
    @endif
@endif
