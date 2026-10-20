@extends('layouts.plain')

@section('title', 'Set up')

@section('content')
    <div class="stack">
        <p class="eyebrow">Setup</p>
        <h1>Welcome to {{ config('anvil.name') }}</h1>
        <p>Setup takes a few minutes. You will see where your data is kept, create your account, name your business and pick how to start your chart of accounts.</p>

        <div class="notice warning" role="status">
            <strong>Pre-release</strong>
            Setup prepares the database and creates your account, and you can then sign in. The bookkeeping itself is not built yet.
        </div>

        @unless ($writable)
            <div class="notice danger" role="alert">
                <strong>The data folder cannot be written to</strong>
                Setup keeps its settings in the data folder, so it cannot finish until this site is allowed to write there. See the shared hosting page in the documentation.
            </div>
        @endunless

        @if ($unlocked)
            <div class="cluster">
                <a class="button primary" href="{{ route('install.database') }}">Start setup</a>
            </div>
        @else
            <form method="post" action="{{ route('install.unlock') }}" class="stack" novalidate>
                @csrf

                <h2>Enter the setup code</h2>
                <p>The setup code shows that you look after this site. It keeps anyone else who finds the site from setting it up first.</p>

                @if ($codeFile === null)
                    <p class="muted">The code could not be saved in the data folder, so there is none to enter yet. Make the data folder writable, then reload this page.</p>
                @elseif ($codeFileIsRelative)
                    <p class="muted">It is in the file <code>{{ $codeFile }}</code>, inside the folder that holds this site's files. If you can run commands on the server, <code>php artisan anvil:setup-code</code> shows it too.</p>
                @else
                    <p class="muted">It is in the file <code>{{ $codeFile }}</code> in this site's data folder (the folder named by <code>ANVIL_DATA_DIR</code>). If you can run commands on the server, <code>php artisan anvil:setup-code</code> shows it too. The desktop app enters it for you when it opens setup.</p>
                @endif

                <x-field name="code" label="Setup code" spellcheck="false" autocomplete="off" autocapitalize="characters"
                         help="Sixteen letters and numbers, like ABCD-EFGH-JKMN-PQRS. Dashes and spaces do not matter." />

                <div class="cluster">
                    <button type="submit" class="button primary">Continue</button>
                </div>
            </form>
        @endif
    </div>
@endsection
