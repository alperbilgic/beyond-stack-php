@if ($stages !== [])
    <nav class="journey-bar" aria-label="Your journey">
        <ol class="container">
            @foreach ($stages as $stage)
                <li @class(['is-done' => $stage['done'], 'is-active' => $stage['current']])>
                    @if ($stage['url'] !== null)
                        <a href="{{ $stage['url'] }}" @if ($stage['current']) aria-current="step" @endif>{{ $stage['label'] }}</a>
                    @else
                        <span @if ($stage['current']) aria-current="step" @endif>{{ $stage['label'] }}</span>
                    @endif
                    @if ($stage['done'])
                        <span class="sr-only">(done)</span>
                    @endif
                </li>
            @endforeach
        </ol>
    </nav>
@endif
