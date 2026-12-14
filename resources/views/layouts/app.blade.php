@inject('currentLearner', 'App\Support\CurrentLearner')
@inject('llmOutage', 'App\Services\Llm\LlmOutageSwitch')
@php
    $shellLearner = $currentLearner->get();
    $shellGoal = $shellLearner?->currentGoal();
    $llmForced = $llmOutage->isForced();
    $llmConfigForced = (bool) config('llm.force_failure');
    $llmEnabled = (bool) config('llm.enabled');
    [$llmLabel, $llmTone] = match (true) {
        $llmForced => ['LLM: simulated outage', 'warning'],
        $llmEnabled => ['LLM: on', 'success'],
        default => ['LLM: off', 'muted'],
    };
    $navItems = [];
    if ($shellLearner !== null) {
        if (Route::has('profile.show')) {
            $navItems[] = ['Profile', route('profile.show')];
        }
        if ($shellGoal !== null && Route::has('gap.show')) {
            $navItems[] = ['Goal', route('gap.show', $shellGoal)];
        } elseif (Route::has('goals.create')) {
            $navItems[] = ['Goal', route('goals.create')];
        }
        if ($shellGoal !== null && Route::has('path.show')) {
            $navItems[] = ['Path', route('path.show', $shellGoal)];
        }
    }
    if (Route::has('review.index')) {
        $navItems[] = ['Review', route('review.index')];
    }
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Dashboard') · Learning paths</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    @stack('styles')
</head>
<body>
    <a class="sr-only skip-link" href="#main">Skip to content</a>
    <header class="site-header">
        <div class="container header-row">
            <a class="brand" href="{{ $shellLearner !== null ? route('home') : route('learners.index') }}"><span class="brand-mark" aria-hidden="true"></span>Learning paths</a>

            @if ($navItems !== [])
                <nav class="site-nav" aria-label="Main">
                    @foreach ($navItems as [$navLabel, $navUrl])
                        <a href="{{ $navUrl }}">{{ $navLabel }}</a>
                    @endforeach
                </nav>
            @endif

            <div class="header-tools">
                <span @class(['current-learner', 'pill' => $shellLearner !== null])>
                    @if ($shellLearner !== null)
                        <span class="muted">Learner:</span> <strong>{{ $shellLearner->display_name }}</strong>
                        <a class="btn-link" href="{{ route('learners.index') }}">Switch</a>
                    @else
                        <a class="btn-link" href="{{ route('learners.index') }}">Choose a learner</a>
                    @endif
                </span>

                <div class="form-inline">
                    <x-badge :tone="$llmTone" class="pill">{{ $llmLabel }}</x-badge>
                    @if ($llmConfigForced)
                        <span class="muted">Set by configuration</span>
                    @elseif ($shellLearner !== null)
                        <form method="POST" action="{{ route('llm.outage') }}">
                            @csrf
                            <button type="submit" class="btn btn-secondary btn-small">
                                {{ session(\App\Services\Llm\LlmOutageSwitch::SESSION_KEY) ? 'End simulated outage' : 'Simulate outage' }}
                            </button>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </header>

    <x-journey-bar />

    <main id="main" class="container stack">
        @if (session('status'))
            <x-alert type="info">{{ session('status') }}</x-alert>
        @endif

        @if ($errors->any())
            <x-alert type="error">
                <p>Please fix the following:</p>
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </x-alert>
        @endif

        @yield('content')
    </main>
</body>
</html>
