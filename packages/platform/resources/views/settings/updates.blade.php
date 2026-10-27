@extends('anvil-ui::layouts.app')

@use('Anvil\Core\Product')

{{--
    Settings > Updates (owner only): this version, the latest update and how it
    ended, and installing a newer version from a package the owner downloaded.

    Given by UpdatesController:
      version       this install's version, or null when it does not know it
      installDir    the program folder (the desktop app), or null
      dataDir       the data folder, which an update never touches
      unavailable   why updates cannot be installed here at all, or null
      record        the latest update (UpdateState fields, plus label, tone and when), or null
      ready         the prepared update when it can be installed now, or null
      readyProblem  why a prepared update cannot be installed now, or null
      applying      true while the update helper is at work
      keyReady      a backup key is set and usable (an update makes a backup first)
      trustedKeys   the ids of the keys a package must be signed with
      uploadLimit   the server's upload limit in words, or null when it sets none
      tooBig        a sentence when the last upload was bigger than the server lets through, else null
--}}

@section('title', 'Updates')
@section('eyebrow', 'Settings')
@section('heading', 'Updates')

@section('content')
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status">
                <strong>{{ session('status') }}</strong>
            </div>
        @endif

        @error('update')
            <div class="notice danger" role="alert">
                <strong>That did not work</strong>
                {{ $message }}
            </div>
        @enderror

        @if ($tooBig !== null)
            <div class="notice danger" role="alert">
                <strong>That file is too big for this server</strong>
                {{ $tooBig }}
            </div>
        @endif

        {{-- This version --}}
        <section class="panel" aria-labelledby="version-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Version</p>
                    <h2 id="version-title">This is version {{ $version ?? '(unknown)' }}</h2>
                </div>
            </div>

            <div class="stack">
                @if ($ready === null && ($record === null || $record['state'] !== 'backed-up'))
                    @include('anvil-ui::partials.illustration', ['name' => 'updates'])
                @endif

                @if ($installDir !== null)
                    <p>The program is in <code>{{ $installDir }}</code>. Your {{ Product::word('data') }}, settings, keys and backups are in the data folder, <code>{{ $dataDir }}</code>, which an update never replaces.</p>
                @endif

                @if ($unavailable !== null)
                    <div class="notice warning" role="status">
                        <strong>Updates cannot be installed here</strong>
                        {{ $unavailable }}
                    </div>
                @endif

                <p class="muted">This app never checks for updates by itself and never downloads anything. There are no public releases yet; when there are, the project's releases page will list them, each with a package for Windows and one for Linux.</p>
            </div>
        </section>

        {{-- The latest update --}}
        @if ($record !== null)
            <section class="panel" aria-labelledby="latest-title">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">Latest update</p>
                        <h2 id="latest-title">Version {{ $record['from'] }} to {{ $record['to'] }}</h2>
                    </div>
                </div>

                <div class="stack">
                    <p>
                        <span class="status {{ $record['tone'] }}">{{ $record['label'] }}</span>
                        @if ($record['when'] !== null) {{ $record['when'] }}. @endif
                    </p>

                    @if ($record['message'] !== null)
                        <div class="notice {{ $record['tone'] === 'danger' ? 'danger' : ($record['tone'] === 'success' ? 'success' : 'info') }}" role="status">
                            <strong>{{ $record['label'] }}</strong>
                            {{ $record['message'] }}
                        </div>
                    @endif

                    @if ($record['state'] === 'backed-up')
                        <p>@if ($applying) The update is being put in place right now. Reload this page in a minute. @else An update was started and did not report how it ended. The launcher's log (<code>logs/launcher.log</code> in the data folder) says how far it got. @endif</p>
                    @endif
                </div>
            </section>
        @endif

        @if ($ready !== null)
            {{-- Ready to install --}}
            <section class="panel" aria-labelledby="ready-title">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">Ready</p>
                        <h2 id="ready-title">Install version {{ $ready['to'] }}</h2>
                    </div>
                </div>

                <div class="stack">
                    <p>The package was checked: it is signed with key <code>{{ $ready['key_id'] }}</code>, which this app trusts, every file in it matches the signed list, it is for this computer, and it is newer than this version. It is unpacked in <code>{{ $ready['staging_dir'] }}</code>. Nothing in use has changed yet.</p>

                    <p>"Install now" does this, in order:</p>
                    <ol>
                        <li>stops this app (the window stops answering for a minute or two);</li>
                        <li>makes a backup of your {{ Product::word('data') }} with your backup key, and checks it;</li>
                        <li>moves the program folder aside to <code>{{ $ready['previous_dir'] }}</code> and puts the new version in its place;</li>
                        <li>starts the new version, which updates the database, and checks that it answers;</li>
                        <li>if the new version does not work: puts the old program folder back and restores your {{ Product::word('data') }} from the backup it just made.</li>
                    </ol>

                    <div class="cluster">
                        <form method="post" action="{{ route('updates.install') }}" novalidate>
                            @csrf
                            <button type="submit" class="button primary" @disabled(! $keyReady || $applying)>Install now</button>
                        </form>

                        <form method="post" action="{{ route('updates.discard') }}" novalidate>
                            @csrf
                            <button type="submit" class="button secondary" @disabled($applying)>Discard</button>
                        </form>
                    </div>

                    <p class="help">Close nothing and keep the computer on while it runs. When it is done, reload this page: it says how the update went.</p>
                </div>
            </section>
        @else
            @if ($readyProblem !== null)
                <div class="notice warning" role="status">
                    <strong>The prepared update cannot be installed</strong>
                    {{ $readyProblem }}
                </div>

                <form method="post" action="{{ route('updates.discard') }}" novalidate>
                    @csrf
                    <button type="submit" class="button secondary">Discard the prepared update</button>
                </form>
            @endif

            {{-- Install an update --}}
            <section class="panel" aria-labelledby="install-title">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">Install</p>
                        <h2 id="install-title">Install an update from a file</h2>
                    </div>
                </div>

                <div class="stack">
                    @unless ($keyReady)
                        <div class="notice warning" role="status">
                            <strong>Set up backups first</strong>
                            An update makes a backup of your {{ Product::word('data') }} before it changes anything, and a backup needs a key. Open <a href="{{ route('backups.show') }}">Settings &gt; Backups</a>, choose "Create a key file", and save a copy of it somewhere other than this computer.
                        </div>
                    @endunless

                    <ol>
                        <li>Download the package for this computer (a file such as <code>{{ Product::id() }}-0.3.1-windows-x86_64.zip</code>) from the project's releases page.</li>
                        <li>Choose it below. It is checked before anything changes: it must be signed with a key this app trusts, every file in it must match the signed list, and it must be newer than this version.</li>
                        <li>Then "Install now" puts it in place, with a backup first and the old version kept.</li>
                    </ol>

                    <form method="post" action="{{ route('updates.prepare') }}" enctype="multipart/form-data" class="stack" novalidate>
                        @csrf

                        <div class="field">
                            <label for="field-package">The update package</label>
                            <input id="field-package" type="file" name="package" accept=".zip" aria-describedby="field-package-help" @disabled($unavailable !== null || ! $keyReady)>
                            <p class="help" id="field-package-help">A ZIP file. @if ($uploadLimit !== null)This app accepts files up to {{ $uploadLimit }}.@endif The package is checked and unpacked beside the program folder, then deleted; it is not kept.</p>
                        </div>

                        <div class="cluster">
                            <button type="submit" class="button primary" @disabled($unavailable !== null || ! $keyReady)>Check and prepare</button>
                        </div>
                    </form>

                    @if ($trustedKeys !== [])
                        <p class="muted">Packages must be signed with {{ count($trustedKeys) === 1 ? 'the key' : 'one of the keys' }} @foreach ($trustedKeys as $id)<code>{{ $id }}</code>{{ $loop->last ? '.' : ', ' }}@endforeach</p>
                    @endif
                </div>
            </section>
        @endif

        {{-- From the command line --}}
        <section class="panel" aria-labelledby="command-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Command line</p>
                    <h2 id="command-title">Installing an update without this page</h2>
                </div>
            </div>

            <div class="stack">
                <p>The launcher does the same from a command line, and says how it went:</p>
                <ul>
                    <li>Windows: <code>launcher.ps1 -Update path\to\package.zip</code> (in the program folder)</li>
                    <li>Linux: <code>{{ Product::id() }}-run --update path/to/package.zip</code></li>
                </ul>
                <p class="muted">To check a package without installing it: <code>-Artisan anvil:update FILE --check</code> on Windows, <code>--artisan anvil:update FILE --check</code> on Linux. The documentation's page on updates describes every step, and what to do if an update cannot be undone.</p>
            </div>
        </section>
    </div>
@endsection
