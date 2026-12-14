<x-card title="Daily time budget">
    <form method="POST" action="{{ route('budget.update') }}" class="stack">
        @csrf
        @method('PUT')

        <div class="form-field">
            <label for="daily_budget_minutes">Minutes per day</label>
            <input
                id="daily_budget_minutes"
                class="num"
                name="daily_budget_minutes"
                type="number"
                min="1"
                max="480"
                placeholder="Full pace (no limit)"
                value="{{ old('daily_budget_minutes', $learner->daily_budget_minutes) }}"
            >
        </div>

        <p class="callout num">
            @if ($learner->daily_budget_minutes !== null)
                Current pace: {{ $learner->daily_budget_minutes }} minutes/day. Clear the field to return to full pace.
            @else
                Default is full pace. Set a budget (for example, 20 minutes) to break longer exercises into smaller parts.
            @endif
        </p>

        <div class="form-inline">
            <button type="submit" class="btn btn-secondary">Save budget</button>
        </div>
    </form>
</x-card>
