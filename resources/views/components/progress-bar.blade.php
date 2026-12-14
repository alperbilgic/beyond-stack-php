@props(['completed', 'total', 'remainingMinutes', 'label' => null])

@php
    $headline = $label ?? "{$completed} of {$total} done";
    $percent = $total > 0 ? (int) min(100, max(0, round($completed / $total * 100))) : 0;
@endphp

<div
    {{ $attributes->class(['progress-summary']) }}
    role="progressbar"
    aria-valuemin="0"
    aria-valuemax="{{ $total }}"
    aria-valuenow="{{ $completed }}"
    aria-valuetext="{{ $headline }}, {{ $remainingMinutes }} min left"
    aria-label="{{ $label ?? 'Progress' }}"
>
    <p class="progress-text num">
        <strong>{{ $headline }}</strong>
        <span class="muted">{{ $remainingMinutes }} min left</span>
    </p>
    <div class="progress">
        <div class="progress-bar" style="width: {{ $percent }}%"></div>
    </div>
</div>
