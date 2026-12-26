@extends('anvil-ui::layouts.split')

{{--
    The wizard's first screen.

    Given by InstallController::welcome():
      writable            whether the data folder can be written to
      unlocked            whether the setup code was entered (or the desktop app opened setup itself)
      desktop             whether this is the desktop app, on the person's own computer
      summary             what setup will ask, as words for one sentence
      codeFile            the code file's name, or its path from the application folder, or null
                          when the code could not be saved
      codeFileIsRelative  whether codeFile is a path from the application folder
      codeFilePath        the file's full path, for the desktop app asked from its own computer only

    The code field comes first, in plain words. Where the code is kept, the
    folder's setting and the command are for whoever runs a server, so they are
    folded under "On a server" (a <details>: it opens without any
    script). The desktop app opens setup by itself and shows none of it.
--}}

@use('Anvil\Core\Product')

@section('status', 'Setup')
@section('title', 'Set up')

@section('content')
    <div class="stack">
        <h1>Welcome to {{ config('anvil.name') }}</h1>
        <p>Setup takes a few minutes. You will {{ $summary }}.</p>

        <div class="notice warning" role="status">
            <strong>Pre-release</strong>
            {{ trim('Setup prepares the database and creates your account, and you can then sign in. '.Product::word('prerelease')) }}
        </div>

        @unless ($writable)
            <div class="notice danger" role="alert">
                <strong>The data folder cannot be written to</strong>
                Setup keeps its settings in the data folder, so it cannot finish until this site is allowed to write there. See the shared hosting page in the documentation.
            </div>
        @endunless

        @if ($unlocked)
            @if ($desktop)
                <p class="muted">Everything stays on this computer. Nothing is sent anywhere.</p>
            @endif

            <div class="cluster">
                <a class="button primary" href="{{ route('install.database') }}">Start setup</a>
            </div>
        @else
            <form method="post" action="{{ route('install.unlock') }}" class="stack" novalidate>
                @csrf

                <h2>Enter the setup code</h2>
                <p>The setup code shows that you look after this site. It keeps anyone else who finds the site from setting it up first.</p>

                @if ($codeFile !== null)
                    <p>The code is in a file. "On a server", below, says where.</p>
                @else
                    <p class="muted">The code could not be saved in the data folder, so there is none to enter yet. Make the data folder writable, then reload this page.</p>
                @endif

                <x-anvil-ui::field name="code" label="Setup code" spellcheck="false" autocomplete="off" autocapitalize="characters"
                         help="Sixteen letters and numbers, like ABCD-EFGH-JKMN-PQRS. Dashes and spaces do not matter." />

                @if ($codeFile !== null)
                    <details class="disclosure server-help">
                        <summary>On a server</summary>
                        @if ($codeFilePath !== null)
                            <p>The code is in the file <code>{{ $codeFile }}</code> in this site's data folder: <code>{{ $codeFilePath }}</code>.</p>
                        @elseif ($codeFileIsRelative)
                            <p>The code is in the file <code>{{ $codeFile }}</code>, inside the folder that holds this site's files.</p>
                        @else
                            <p>The code is in the file <code>{{ $codeFile }}</code> in this site's data folder.</p>
                        @endif
                        <p>The data folder is the one named by <code>ANVIL_DATA_DIR</code>. If you can run commands on the server, this shows the code too:</p>
                        <p><code>php artisan anvil:setup-code</code></p>
                    </details>
                @endif

                <div class="cluster">
                    <button type="submit" class="button primary">Continue</button>
                </div>
            </form>
        @endif
    </div>
@endsection
