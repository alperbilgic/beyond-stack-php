@props(['title' => ''])

<section {{ $attributes->class(['card']) }}>
    @if ($title !== '')
        <h2 class="card-title">{{ $title }}</h2>
    @endif
    <div class="stack">
        {{ $slot }}
    </div>
</section>
