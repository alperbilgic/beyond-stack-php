@extends('layouts.app')

@section('title', 'Import a CV')

@push('styles')
<style>
    .sample-choices {
        display: flex;
        flex-wrap: wrap;
        align-items: flex-end;
        gap: var(--space);
    }

    .sample-choice {
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        gap: 0.25rem;
        min-width: 0;
    }

    .sample-choice label {
        font-weight: 600;
    }
</style>
@endpush

@section('content')
    <div class="page-header">
        <div>
            <h1>Import a CV</h1>
            <p class="muted">You review the draft before anything is saved. The file and its text are not kept.</p>
        </div>
        <a class="btn btn-secondary" href="{{ route('profile.show') }}">Back to profile</a>
    </div>

    @if (session('cv_recovery'))
        <x-alert type="warning">
            <p><strong>We couldn't read any skills</strong></p>
            <p>
                <a href="{{ route('profile.import') }}">Try again</a> ·
                <a href="{{ route('profile.show') }}">Enter skills manually</a>
            </p>
        </x-alert>
    @endif

    <x-card title="Upload a PDF">
        <form method="POST" action="{{ route('profile.import.store') }}" enctype="multipart/form-data" class="stack">
            @csrf
            <div class="form-field">
                <label for="cv_file">CV as a text PDF, up to 5 MB</label>
                <input id="cv_file" name="cv_file" type="file" accept="application/pdf" aria-describedby="cv_file-help">
                <span id="cv_file-help" class="muted">A scanned image has no text to read. Paste the text instead.</span>
            </div>
            <div><button type="submit" class="btn btn-primary">Read PDF</button></div>
        </form>
    </x-card>

    <x-card title="Paste text">
        <form method="POST" action="{{ route('profile.import.store') }}" class="stack">
            @csrf
            <div class="form-field">
                <label for="cv_text">CV text</label>
                <textarea id="cv_text" name="cv_text" rows="8" maxlength="50000" aria-describedby="cv_text-help"></textarea>
                <span id="cv_text-help" class="muted">Up to 50,000 characters.</span>
            </div>
            <div><button type="submit" class="btn btn-primary">Read text</button></div>
        </form>
    </x-card>

    <x-card title="Use a sample CV">
        <p class="muted">Both samples are fictional.</p>
        <form method="POST" action="{{ route('profile.import.store') }}" class="sample-choices">
            @csrf
            @foreach ($samples as $slug => $label)
                <div class="sample-choice">
                    <label for="sample-{{ $slug }}">Fictional CV: {{ $label }}</label>
                    <button type="submit" id="sample-{{ $slug }}" class="btn btn-secondary" name="sample" value="{{ $slug }}">{{ $label }}</button>
                </div>
            @endforeach
        </form>
    </x-card>
@endsection
