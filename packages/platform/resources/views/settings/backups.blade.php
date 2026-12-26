@extends('anvil-ui::layouts.app')

@use('Anvil\Core\Product')

{{--
    Settings > Backups (owner only): the last backup and how it went, the
    schedule and retention, where the key comes from, the backups in the folder,
    "Back up now", a download, and how to restore.

    Given by BackupsController:
      missing    a sentence when PHP lacks what backups need (sodium, zip), else null
      key        where the key comes from and whether it can be used (never the key itself)
      copy       about a copy of the key file: offer (the app made the key file, so it can give a
                 copy), grant (one download without the password is allowed now), saved (when the
                 owner said a copy is saved, or null), downloads and lastDownload
      folder     where backups are kept
      backups    the backups in the folder: name, made, size
      last       the last run, or null
      runs       the latest runs
      schedule   enabled, time, timezone, catchUp (the check for a missed backup is on), catchUpHours
      clock      the name of the install's time zone, which the times are shown in
      retention  how many days, weeks and months are kept
--}}

@section('title', 'Backups')
@section('eyebrow', 'Settings')
@section('heading', 'Backups')

@section('content')
    {{-- A key or passphrase that a setting names: which setting is for whoever runs the server, in the fold at the end. --}}
    @php($keyFromEnvironment = $key['set'] && str_contains((string) $key['label'], 'ANVIL_'))

    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status">
                <strong>{{ session('status') }}</strong>
            </div>
        @endif

        @error('backup')
            <div class="notice danger" role="alert">
                <strong>That did not work</strong>
                {{ $message }}
            </div>
        @enderror

        @if ($missing !== null)
            <div class="notice warning" role="status">
                <strong>Backups cannot be made here</strong>
                {{ $missing }}
            </div>
        @endif

        {{-- Status --}}
        <section class="panel" aria-labelledby="status-title">
            <div class="panel-heading">
                <div>
                    <h2 id="status-title">Your last backup</h2>
                </div>
            </div>

            <div class="stack">
                @if ($last === null)
                    <p class="muted">No backup has been made yet.</p>
                @else
                    <p>
                        <span class="status {{ $last['ok'] ? 'success' : 'danger' }}">{{ $last['status'] }}</span>
                        {{ $last['when'] }}, started by {{ $last['startedBy'] }}.
                    </p>

                    @if ($last['ok'])
                        <p class="muted">{{ $last['file'] }} ({{ $last['size'] }}).</p>
                    @else
                        <div class="notice danger" role="status">
                            <strong>The last backup failed</strong>
                            {{ $last['error'] }}
                        </div>
                    @endif
                @endif

                @if ($schedule['enabled'])
                    <p>A backup is scheduled every day at {{ $schedule['time'] }} ({{ $schedule['timezone'] }}). It happens only if something runs the scheduler at that time: the desktop app while it is open, or a server's own scheduler (see "On a server" below).</p>

                    @if ($schedule['catchUp'])
                        <p>If the computer was switched off at that time, a catch-up check makes the missed backup later: every hour while the scheduler runs, and each time the desktop app starts. It makes one only when today's time has passed and there is no backup from the last {{ $schedule['catchUpHours'] }} {{ $schedule['catchUpHours'] === 1 ? 'hour' : 'hours' }}, and it tries once a day at most. A catch-up shows in the history below as "Catch-up".</p>
                    @else
                        <p class="muted">The catch-up check is switched off, so a computer that is switched off at that time makes no backup that day.</p>
                    @endif
                @else
                    <p>The daily backup is switched off. Backups are made only when you ask.</p>
                @endif

                <p class="muted">After each scheduled or catch-up backup, old ones are cleaned up: the newest backup of each of the last {{ $retention->daily }} days, {{ $retention->weekly }} weeks and {{ $retention->monthly }} months is kept. The newest backup is always kept. So is the backup made just before the last update, which is the way back to the version before it. "Back up now" never deletes anything itself, but the next scheduled backup applies these rules to what it made, so copy a backup you want to keep for good somewhere else.</p>
            </div>
        </section>

        {{-- Key --}}
        <section class="panel" aria-labelledby="key-title">
            <div class="panel-heading">
                <div>
                    <h2 id="key-title">The key that seals your backups</h2>
                </div>
            </div>

            <div class="stack">
                @if (! $key['set'])
                    <div class="notice warning" role="status">
                        <strong>No backup key is set</strong>
                        Backups do not run until there is one, and the daily backup is recorded as failed.
                    </div>

                    <p>A backup is encrypted, and the key is the only way to open it. The simplest key is a key file: a short text file that this app makes for you in its data folder. You can also use a passphrase instead, set in the environment (see "On a server" below).</p>

                    @if ($key['canCreate'])
                        <form method="post" action="{{ route('backups.key.create') }}" class="stack" novalidate>
                            @csrf

                            <div class="cluster">
                                <button type="submit" class="button primary">Create a key file</button>
                            </div>
                        </form>
                    @else
                        <p class="muted">A file is already at {{ $key['defaultPath'] }} but it is not being used. Check that it is the right file.</p>
                    @endif
                @else
                    <p>Backups are sealed with <strong>{{ $key['kind'] === 'passphrase' ? 'a passphrase' : 'a key file' }}</strong>. {{ $keyFromEnvironment ? 'It is set in the environment (see "On a server" below)' : $key['label'] }}.@if ($key['path'] !== null) The file is <code>{{ $key['path'] }}</code>.@endif</p>

                    @if ($key['problem'] !== null)
                        <div class="notice danger" role="alert">
                            <strong>The key cannot be used</strong>
                            {{ $key['problem'] }}
                        </div>
                    @endif
                @endif

                <div class="notice warning" role="note">
                    <strong>Keep a copy of the key somewhere else</strong>
                    A backup is for the day this computer is gone, and the key must not be gone with it. Without the key, no one can open a backup, including you and including the project. A key kept only on this computer, beside the backups, protects them only from someone who gets the backups alone; it does not survive losing the computer. Copy the key file (or write the passphrase down) in a password manager or on a drive that you keep elsewhere. Anyone who has a copy can open your backups, so keep it as private as a password. This page never shows the key.
                </div>

                @error('key_copy')
                    <div class="notice danger" role="alert">
                        <strong>No copy was sent</strong>
                        {{ $message }}
                    </div>
                @enderror

                @if ($copy['offer'])
                    <div class="stack" id="key-copy">
                        <h3>Save a copy of your key</h3>

                        @if ($copy['saved'] !== null)
                            <p class="muted">You said on {{ $copy['saved'] }} that a copy is saved somewhere else.@if ($copy['downloads'] > 0) A copy was downloaded {{ $copy['downloads'] }} {{ $copy['downloads'] === 1 ? 'time' : 'times' }}, last on {{ $copy['lastDownload'] }}.@endif</p>
                        @else
                            <p>You have not said yet that a copy is saved. The copy is the key file itself, a few lines of text, sent to your browser as a download. It is never shown on a page.@if ($copy['downloads'] > 0) A copy was downloaded {{ $copy['downloads'] }} {{ $copy['downloads'] === 1 ? 'time' : 'times' }}, last on {{ $copy['lastDownload'] }}.@endif</p>
                        @endif

                        <form method="post" action="{{ route('backups.key.copy') }}" class="stack" novalidate>
                            @csrf

                            @if ($copy['grant'])
                                <p>The key file was just made, so you can download one copy now without your password.</p>
                            @else
                                <x-anvil-ui::field name="password" label="Your password" type="password" :secret="true" autocomplete="current-password" help="Needed to download a copy of the key file. Each download is noted in the application log, without the key." />
                            @endif

                            <div class="cluster">
                                <button type="submit" class="button primary">Download a copy of the key file</button>
                            </div>
                        </form>

                        @if ($copy['saved'] === null)
                            <form method="post" action="{{ route('backups.key.saved') }}" class="stack" novalidate>
                                @csrf

                                <p class="help">When the copy is somewhere other than this computer, say so, and the reminder goes away.</p>

                                <div class="cluster">
                                    <button type="submit" class="button secondary">I have saved a copy</button>
                                </div>
                            </form>
                        @endif
                    </div>
                @elseif ($key['set'] && $key['problem'] === null)
                    <p class="muted">This key does not come from a key file that this app made, so the app cannot give you a copy. Keep your own copy of it somewhere other than this computer.</p>
                @endif
            </div>
        </section>

        {{-- Back up now --}}
        <section class="panel" aria-labelledby="now-title">
            <div class="panel-heading">
                <div>
                    <h2 id="now-title">Back up now</h2>
                </div>
            </div>

            <div class="stack">
                <p>This makes a backup of everything in this install: your accounts (with their password hashes), all of your {{ Product::word('organization') }} data, the {{ Product::word('organization') }} name and address, and your logo and accent color. It does not hold the database settings or the database password. The backup is encrypted, then opened again and checked before it is kept.</p>

                <form method="post" action="{{ route('backups.run') }}" class="stack" novalidate>
                    @csrf

                    <div class="cluster">
                        <button type="submit" class="button primary" @disabled($missing !== null || ! $key['set'] || $key['problem'] !== null)>Back up now</button>
                    </div>
                </form>

                <p class="help">Making a backup can take a moment on a big install; leave the page open. If this site is on shared hosting that cuts long requests short, see "On a server" below.</p>
            </div>
        </section>

        {{-- The backups --}}
        <section class="panel" aria-labelledby="list-title">
            <div class="panel-heading">
                <div>
                    <h2 id="list-title">Your backups</h2>
                </div>
            </div>

            <div class="stack">
                @if ($backups === [])
                    <div class="empty-state">
                        @include('anvil-ui::partials.illustration', ['name' => 'backups'])
                        <p>There are no backups in the backups folder yet.</p>
                    </div>
                @else
                    <div class="table-wrap">
                        <table class="table-stack">
                            <caption>Newest first. Times are on this install's clock: {{ $clock }}.</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Backup</th>
                                    <th scope="col">Made</th>
                                    <th scope="col" class="numeric">Size</th>
                                    <th scope="col"><span class="visually-hidden">Download</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($backups as $backup)
                                    <tr>
                                        <td data-label="Backup"><code>{{ $backup['name'] }}</code></td>
                                        <td data-label="Made">{{ $backup['made'] }}</td>
                                        <td class="numeric" data-label="Size">{{ $backup['size'] }}</td>
                                        <td>
                                            <form method="post" action="{{ route('backups.download') }}" novalidate>
                                                @csrf
                                                <input type="hidden" name="file" value="{{ $backup['name'] }}">
                                                <button type="submit" class="button secondary small">Download</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <p class="help">They are in <code>{{ $folder }}</code>. A backup on the same computer does not protect you from losing the computer: copy backups somewhere else too, such as another drive or storage you keep elsewhere. Downloading is limited to six a minute.</p>
            </div>
        </section>

        {{-- Restoring --}}
        <section class="panel" aria-labelledby="restore-title">
            <div class="panel-heading">
                <div>
                    <h2 id="restore-title">How to restore a backup</h2>
                </div>
            </div>

            <div class="stack">
                <p>A restore goes into an install that has no data yet, so it can never merge into or overwrite someone's {{ Product::word('data') }}. That is why it is done on a new install, not on this page. On a new install, the setup pages have a "restore" link on the account step that takes the backup file and the key file or passphrase in the browser, so a computer with no command line can restore too.</p>

                <ol>
                    <li>Install the <strong>same version</strong> of {{ config('anvil.name') }} where you want the {{ Product::word('data') }}, and run its setup as far as choosing the database.</li>
                    <li>Put the backup file and your key file (or know your passphrase) on that computer.</li>
                    <li>On the account step, choose "restore", and give it the backup file and the key file or passphrase.</li>
                    <li>Sign in with an account from the install the backup came from.</li>
                </ol>

                <p class="muted">A restore opens and checks the whole backup before it changes anything, refuses a different version or a database that already holds data, and changes nothing if it is refused or fails. Practice it once on a spare install, before you need it. The details are in the backup and restore page of the documentation.</p>
            </div>
        </section>

        {{-- Recent runs --}}
        <section class="panel" aria-labelledby="runs-title">
            <div class="panel-heading">
                <div>
                    <h2 id="runs-title">Recent backups and failures</h2>
                </div>
            </div>

            <div class="stack">
                @if ($runs === [])
                    <p class="muted">Nothing has run yet.</p>
                @else
                    <div class="table-wrap">
                        <table class="table-stack">
                            <caption>Latest first. Times are on this install's clock: {{ $clock }}. A failure says why, in words that never include the key.</caption>
                            <thead>
                                <tr>
                                    <th scope="col">When</th>
                                    <th scope="col">Started by</th>
                                    <th scope="col">Result</th>
                                    <th scope="col">Details</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($runs as $run)
                                    <tr>
                                        <td data-label="When">{{ $run['when'] }}</td>
                                        <td data-label="Started by">{{ $run['trigger'] }}</td>
                                        <td data-label="Result"><span class="status {{ $run['ok'] ? 'success' : 'danger' }}">{{ $run['status'] }}</span></td>
                                        <td data-label="Details" class="long-words">
                                            @if ($run['ok'])
                                                {{ $run['file'] }} ({{ $run['size'] }})
                                            @else
                                                {{ $run['error'] }}
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </section>

        {{-- What only the person who runs a server needs: commands, and settings in the environment. --}}
        <details class="disclosure server-help">
            <summary>On a server</summary>
            <div class="stack-sm">
                @if ($keyFromEnvironment)
                    <p>The key in use: {{ lcfirst($key['label']) }}.</p>
                @endif
                @foreach ($key['ignored'] as $other)
                    <p>Not used, because another source comes first: {{ lcfirst($other) }}.</p>
                @endforeach

                <p><strong>The daily backup.</strong> A cron line that runs <code>php artisan schedule:run</code> every minute makes it on time. <code>ANVIL_BACKUP_SCHEDULE</code> switches the daily backup on or off, and <code>ANVIL_BACKUP_CATCH_UP</code> the catch-up check.</p>
                <p><strong>A passphrase instead of a key file.</strong> Set <code>ANVIL_BACKUP_PASSPHRASE</code>, or name a file that holds it with <code>ANVIL_BACKUP_PASSPHRASE_FILE</code>.</p>
                <p><strong>A backup now.</strong> <code>php artisan anvil:backup</code> makes one where shared hosting cuts long requests short.</p>
                <p><strong>Restoring by command,</strong> on the new install, in place of its setup pages:</p>
                <ul>
                    <li><code>php artisan migrate</code> makes the tables.</li>
                    <li>Check the backup first, if you like: <code>php artisan anvil:backup:verify path/to/backup.anvilbak --key-file=path/to/backup.key</code></li>
                    <li>Restore it: <code>php artisan anvil:backup:restore path/to/backup.anvilbak --key-file=path/to/backup.key</code>. For a passphrase, use <code>--passphrase-file=path/to/file</code>, or leave the option out and type it when asked.</li>
                </ul>
            </div>
        </details>
    </div>
@endsection
