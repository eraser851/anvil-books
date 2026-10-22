@extends('layouts.app')

{{--
    Settings > Backups (owner only): the last backup and how it went, the
    schedule and retention, where the key comes from, the backups in the folder,
    "Back up now", a download, and how to restore.

    Given by BackupsController:
      missing    a sentence when PHP lacks what backups need (sodium, zip), else null
      key        where the key comes from and whether it can be used (never the key itself)
      folder     where backups are kept
      backups    the backups in the folder: name, made, size
      last       the last run, or null
      runs       the latest runs
      schedule   enabled, time, timezone
      retention  how many days, weeks and months are kept
--}}

@section('title', 'Backups')
@section('eyebrow', 'Settings')
@section('heading', 'Backups')

@section('content')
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
                    <p class="eyebrow">Status</p>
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
                    <p>A backup is scheduled every day at {{ $schedule['time'] }} ({{ $schedule['timezone'] }}). It happens only if something runs the scheduler at that time: a cron line that runs <code>php artisan schedule:run</code> every minute, or the desktop app while it is open. A computer that is switched off makes no backup that day.</p>
                @else
                    <p>The daily backup is switched off (<code>ANVIL_BACKUP_SCHEDULE</code>). Backups are made only when you ask.</p>
                @endif

                <p class="muted">After each scheduled backup, old ones are cleaned up: the newest backup of each of the last {{ $retention->daily }} days, {{ $retention->weekly }} weeks and {{ $retention->monthly }} months is kept. The newest backup is always kept. "Back up now" never deletes anything itself, but the next scheduled backup applies these rules to what it made, so copy a backup you want to keep for good somewhere else.</p>
            </div>
        </section>

        {{-- Key --}}
        <section class="panel" aria-labelledby="key-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Key</p>
                    <h2 id="key-title">The key that seals your backups</h2>
                </div>
            </div>

            <div class="stack">
                @if (! $key['set'])
                    <div class="notice warning" role="status">
                        <strong>No backup key is set</strong>
                        Backups do not run until there is one, and the daily backup is recorded as failed.
                    </div>

                    <p>A backup is encrypted, and the key is the only way to open it. The simplest key is a key file: a short text file that this app makes for you in its data folder. You can also use a passphrase instead, set in the environment (see below).</p>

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
                    <p>Backups are sealed with <strong>{{ $key['kind'] === 'passphrase' ? 'a passphrase' : 'a key file' }}</strong>. {{ $key['label'] }}.@if ($key['path'] !== null) The file is <code>{{ $key['path'] }}</code>.@endif</p>

                    @if ($key['problem'] !== null)
                        <div class="notice danger" role="alert">
                            <strong>The key cannot be used</strong>
                            {{ $key['problem'] }}
                        </div>
                    @endif

                    @foreach ($key['ignored'] as $other)
                        <p class="muted">Not used, because another source comes first: {{ lcfirst($other) }}.</p>
                    @endforeach
                @endif

                <div class="notice warning" role="note">
                    <strong>Keep a copy of the key somewhere else</strong>
                    A backup is for the day this computer is gone, and the key must not be gone with it. Copy the key file (or write the passphrase down) in a password manager or on a drive that you keep elsewhere. Without it, no one can open a backup, including you. This page never shows the key.
                </div>
            </div>
        </section>

        {{-- Back up now --}}
        <section class="panel" aria-labelledby="now-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Now</p>
                    <h2 id="now-title">Back up now</h2>
                </div>
            </div>

            <div class="stack">
                <p>This makes a backup of everything in this install: your accounts (with their password hashes), all of your business data, the business name and address, and your logo and accent color. It does not hold the database settings or the database password. The backup is encrypted, then opened again and checked before it is kept.</p>

                <form method="post" action="{{ route('backups.run') }}" class="stack" novalidate>
                    @csrf

                    <div class="cluster">
                        <button type="submit" class="button primary" @disabled($missing !== null || ! $key['set'] || $key['problem'] !== null)>Back up now</button>
                    </div>
                </form>

                <p class="help">Making a backup can take a moment on a big install; leave the page open. If this site is on shared hosting that cuts long requests short, make backups with <code>php artisan anvil:backup</code> or the scheduler instead.</p>
            </div>
        </section>

        {{-- The backups --}}
        <section class="panel" aria-labelledby="list-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Files</p>
                    <h2 id="list-title">Your backups</h2>
                </div>
            </div>

            <div class="stack">
                @if ($backups === [])
                    <p class="muted">There are no backups in the backups folder yet.</p>
                @else
                    <div class="table-wrap">
                        <table>
                            <caption>Newest first. Times are UTC.</caption>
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
                                        <td><code>{{ $backup['name'] }}</code></td>
                                        <td>{{ $backup['made'] }}</td>
                                        <td class="numeric">{{ $backup['size'] }}</td>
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
                    <p class="eyebrow">Restoring</p>
                    <h2 id="restore-title">How to restore a backup</h2>
                </div>
            </div>

            <div class="stack">
                <p>A restore goes into an install that has no data yet, so it can never merge into or overwrite someone's books. That is why it is done on a new install, not on this page.</p>

                <ol>
                    <li>Install the <strong>same version</strong> of {{ config('anvil.name') }} where you want the books, and run its setup as far as choosing the database. (If you can run commands there, <code>php artisan migrate</code> makes the tables.)</li>
                    <li>Put the backup file and your key file (or know your passphrase) on that computer.</li>
                    <li>Check the backup first, if you like: <code>php artisan anvil:backup:verify path/to/backup.anvilbak --key-file=path/to/backup.key</code></li>
                    <li>Restore it: <code>php artisan anvil:backup:restore path/to/backup.anvilbak --key-file=path/to/backup.key</code>. For a passphrase, use <code>--passphrase-file=path/to/file</code>, or leave the option out and type it when asked.</li>
                    <li>Sign in with an account from the install the backup came from.</li>
                </ol>

                <p class="muted">A restore opens and checks the whole backup before it changes anything, refuses a different version or a database that already holds data, and changes nothing if it is refused or fails. Practice it once on a spare install, before you need it. The details are in the backup and restore page of the documentation.</p>
            </div>
        </section>

        {{-- Recent runs --}}
        <section class="panel" aria-labelledby="runs-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">History</p>
                    <h2 id="runs-title">Recent backups and failures</h2>
                </div>
            </div>

            <div class="stack">
                @if ($runs === [])
                    <p class="muted">Nothing has run yet.</p>
                @else
                    <div class="table-wrap">
                        <table>
                            <caption>Latest first. Times are UTC. A failure says why, in words that never include the key.</caption>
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
                                        <td>{{ $run['when'] }}</td>
                                        <td>{{ $run['trigger'] }}</td>
                                        <td><span class="status {{ $run['ok'] ? 'success' : 'danger' }}">{{ $run['status'] }}</span></td>
                                        <td>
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
    </div>
@endsection
