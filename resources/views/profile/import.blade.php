@extends('layouts.app')

@section('title', 'Import a CV')

@section('content')
    <h1>Import a CV</h1>
    <p class="muted">You review the draft before anything is saved. The file and its text are not kept.</p>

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
                <input id="cv_file" name="cv_file" type="file" accept="application/pdf">
            </div>
            <div><button type="submit" class="btn btn-primary">Read PDF</button></div>
        </form>
    </x-card>

    <x-card title="Paste text">
        <form method="POST" action="{{ route('profile.import.store') }}" class="stack">
            @csrf
            <div class="form-field">
                <label for="cv_text">CV text</label>
                <textarea id="cv_text" name="cv_text" rows="8" maxlength="50000"></textarea>
            </div>
            <div><button type="submit" class="btn btn-primary">Read text</button></div>
        </form>
    </x-card>

    <x-card title="Use a sample CV">
        <p class="muted">Both samples are fictional.</p>
        <form method="POST" action="{{ route('profile.import.store') }}" class="form-inline">
            @csrf
            @foreach ($samples as $slug => $label)
                <button type="submit" class="btn btn-secondary" name="sample" value="{{ $slug }}">{{ $label }}</button>
            @endforeach
        </form>
    </x-card>
@endsection
