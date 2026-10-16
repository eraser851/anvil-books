@extends('layouts.plain')

@section('title', 'Set up')

@section('content')
    <div class="stack">
        <p class="eyebrow">Setup</p>
        <h1>Welcome to {{ config('anvil.name') }}</h1>
        <p>Setup takes a few minutes. You will choose where your data is kept, create your account, name your business and pick how to start your chart of accounts.</p>

        <div class="notice warning" role="status">
            <strong>Pre-release</strong>
            Setup saves your answers and creates your account, and that is all it does so far. Nothing else works yet.
        </div>

        @unless ($writable)
            <div class="notice danger" role="alert">
                <strong>The data folder cannot be written to</strong>
                Setup keeps its settings in the data folder, so it cannot finish until this site is allowed to write there. See the shared hosting page in the documentation.
            </div>
        @endunless

        <div class="cluster">
            <a class="button primary" href="{{ route('install.database') }}">Start setup</a>
        </div>
    </div>
@endsection
