@extends('layouts.app')

@section('title', 'Choose a learner')

@push('styles')
<style>
    .learner-table td {
        vertical-align: middle;
    }

    .learner-table td:last-child {
        text-align: right;
    }

    .learner-table .badge {
        margin-left: 0.35rem;
    }

    .new-learner {
        max-width: 24rem;
    }

    @media (max-width: 40rem) {
        .learner-table td:last-child {
            text-align: left;
        }
    }
</style>
@endpush

@section('content')
    <div class="page-header">
        <div>
            <h1>Choose a learner</h1>
            <p class="muted">Profiles are fictional and need no login. Pick one to continue, or start a blank profile.</p>
        </div>
    </div>

    <x-card title="Learners">
        @if ($learners->isEmpty())
            <p>No learners yet. Create one below.</p>
        @else
            <table class="table learner-table">
                <thead>
                    <tr>
                        <th scope="col">Name</th>
                        <th scope="col">Summary</th>
                        <th scope="col"><span class="sr-only">Action</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($learners as $learner)
                        <tr>
                            <td>
                                <strong>{{ $learner->display_name }}</strong>
                                @if ($current?->is($learner))
                                    <x-badge tone="success">Current</x-badge>
                                @endif
                            </td>
                            <td class="muted">{{ $learner->experience_summary }}</td>
                            <td>
                                <form method="POST" action="{{ route('learners.switch', $learner) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-primary">Switch to {{ $learner->display_name }}</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-card>

    <x-card title="New learner">
        <form method="POST" action="{{ route('learners.store') }}" class="stack new-learner">
            @csrf
            <div class="form-field">
                <label for="display_name">Display name</label>
                <input id="display_name" name="display_name" type="text" maxlength="100" required value="{{ old('display_name') }}">
            </div>
            <div>
                <button type="submit" class="btn btn-primary">Create learner</button>
            </div>
        </form>
    </x-card>
@endsection
