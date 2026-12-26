@extends('anvil-ui::layouts.split')

@use('Anvil\Core\Product')

{{--
    The setup wizard's restore page: bring the product's data back from an encrypted backup
    instead of creating a new account.

    Given by InstallRestoreController:
      missing      a sentence when PHP lacks what backups need (sodium, zip), else null
      uploadsOn    false when PHP has file uploads switched off
      uploadLimit  the server's upload limit in words, such as 64 MB, or null when it sets none
      tooBig       a sentence when the last request was bigger than the server lets through, else null
      keepRefusal  null when a key file can be kept here for new backups, else the reason (a key is already set)
--}}

@section('status', 'Setup')
@section('title', 'Restore from a backup')

@section('content')
    @php($usable = $missing === null && $uploadsOn)

    <form method="post" action="{{ route('install.restore.store') }}" enctype="multipart/form-data" class="stack-lg" novalidate>
        @csrf

        <h1>Restore from a backup</h1>

        <p class="muted">Use this instead of creating a new account when you are bringing your {{ Product::word('data') }} back from an encrypted backup (a file that ends in <code>.anvilbak</code>), for example after losing a computer. Both installs must be the same version of {{ config('anvil.name') }}.</p>

        @include('anvil-platform::install.partials.errors')

        <div class="notice info">
            <strong>What restoring does</strong>
            It opens the whole backup and checks every part of it before it changes anything. It brings in the accounts (with their passwords), all of the data, the {{ Product::word('organization') }} name and address, and the logo and accent color. It keeps the database you chose in the earlier step, and it goes only into a database that holds no data. If anything is wrong with the backup or the key, nothing is restored.
        </div>

        <div class="notice warning" role="note">
            <strong>The key is not part of the backup</strong>
            The key file or passphrase is used once, to open the backup, and is not kept unless you ask for it below. This install will have no backup key afterwards, and makes no backups until it has one: sign in and make one in Settings &gt; Backups, or keep the key file you give here. Keep the old key for as long as you keep the old backups.
        </div>

        @if ($tooBig !== null)
            <div class="notice danger" role="alert">
                <strong>That file is too big for this server</strong>
                {{ $tooBig }}
            </div>
        @endif

        @if ($missing !== null)
            <div class="notice warning" role="status">
                <strong>Backups cannot be opened here</strong>
                {{ $missing }}
            </div>
        @endif

        @unless ($uploadsOn)
            <div class="notice warning" role="status">
                <strong>Uploads are switched off</strong>
                PHP on this server does not accept file uploads (the <code>file_uploads</code> setting), so a backup cannot be sent through this page. If you can run commands, see "On a server" below.
            </div>
        @endunless

        <div class="field">
            <label for="field-backup">The backup file</label>
            <input id="field-backup"
                   type="file"
                   name="backup"
                   accept=".anvilbak"
                   aria-describedby="field-backup-help @error('backup') field-backup-error @enderror"
                   @error('backup') aria-invalid="true" @enderror
                   @disabled(! $usable)>
            <p class="help" id="field-backup-help">A file such as <code>{{ Product::id() }}-backup-20261022-023000.anvilbak</code>, made by Settings &gt; Backups. @if ($uploadLimit !== null)This server accepts files up to {{ $uploadLimit }}.@else This server sets no limit on the size of an upload.@endif For a bigger backup, see "On a server" below.</p>
            @error('backup')
                <p class="error" id="field-backup-error">{{ $message }}</p>
            @enderror
        </div>

        <div class="stack">
            <p><strong>What opens it</strong>: the key file the backup was sealed with, or the passphrase, whichever your backup used. Give one of them.</p>

            <div class="field">
                <label for="field-key-file">The key file <span class="muted">(optional)</span></label>
                <input id="field-key-file"
                       type="file"
                       name="key_file"
                       aria-describedby="field-key-file-help @error('key_file') field-key-file-error @enderror"
                       @error('key_file') aria-invalid="true" @enderror
                       @disabled(! $usable)>
                <p class="help" id="field-key-file-help">The small text file that Settings &gt; Backups made, usually called <code>backup.key</code>, or the copy you saved.</p>
                @error('key_file')
                    <p class="error" id="field-key-file-error">{{ $message }}</p>
                @enderror
            </div>

            <x-anvil-ui::field name="passphrase" label="Or the passphrase" type="password" :secret="true" :optional="true" autocomplete="off" spellcheck="false" help="Only if the backup was sealed with a passphrase. It is used once and not kept, and it is never shown again." :disabled="! $usable" />

            @if ($keepRefusal === null)
                <div class="field">
                    <label class="choice"><input id="field-keep-key" type="checkbox" name="keep_key" value="1" aria-describedby="field-keep-key-help" @checked(old('keep_key')) @disabled(! $usable)> Keep this key file for future backups</label>
                    <p class="help" id="field-keep-key-help">Off unless you tick it. A restored install has no backup key, so it makes no backups until it has one. Ticking this saves the key file you gave above as this install's backup key, in its data folder and readable by you only, so new backups are sealed with the key you already have. It works with a key file only, never with a passphrase. A key kept beside the backups protects them only from someone who has the backups alone, so keep your own copy of it somewhere other than this computer.</p>
                </div>
            @else
                <p class="muted">{{ $keepRefusal }}</p>
            @endif
        </div>

        <details class="disclosure server-help">
            <summary>On a server</summary>
            <div class="stack-sm">
                <p><code>php artisan anvil:backup:restore</code> restores a backup without this page, also one that is too big for an upload.</p>
                <p>A backup made by <code>php artisan anvil:backup</code> and a key file made by <code>php artisan anvil:backup:key</code> work here too.</p>
            </div>
        </details>

        <div class="cluster">
            <a class="button secondary" href="{{ route('install.owner') }}">Back</a>
            <button type="submit" class="button primary" @disabled(! $usable)>Restore</button>
        </div>
    </form>
@endsection
