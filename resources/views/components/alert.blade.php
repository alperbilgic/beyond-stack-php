@props(['type' => 'info'])

<div {{ $attributes->class(['alert', 'alert-'.$type]) }} role="{{ $type === 'error' ? 'alert' : 'status' }}">
    {{ $slot }}
</div>
