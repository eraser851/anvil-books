@extends('anvil-ui::layouts.split')

@use('Anvil\Core\Product')

{{--
    The setup wizard's import page: bring in an export made by another install
    of the same version instead of creating a new account.

    Given by InstallImportController:
      available    false when PHP has no zip support (the zip extension)
      uploadLimit  the server's upload limit as PHP reports it, such as 64M
--}}

@section('status', 'Setup')
@section('title', 'Import an export')

@section('content')
    <form method="post" action="{{ route('install.import.store') }}" enctype="multipart/form-data" class="stack-lg" novalidate>
        @csrf

        <h1>Import an export</h1>

        <p class="muted">Use this instead of creating a new account when you are moving from another install of {{ config('anvil.name') }}, for example from the desktop app to a web host. Both installs must be the same version.</p>

        @include('anvil-platform::install.partials.errors')

        <div class="notice info">
            <strong>What importing does</strong>
            It checks the file before it changes anything. It brings in the accounts (with their passwords), all of the data, the {{ Product::word('organization') }} name and address, and the logo and accent color. It keeps the database you chose in the earlier step. Afterwards you sign in with an account from the install the file came from. If anything goes wrong, nothing is imported.
        </div>

        @unless ($available)
            <div class="notice warning" role="status">
                <strong>Exports cannot be read here</strong>
                PHP on this server has no zip support (the zip extension), so an export file cannot be opened.
            </div>
        @endunless

        <div class="field">
            <label for="field-export">The export file</label>
            <input id="field-export"
                   type="file"
                   name="export"
                   accept=".zip,application/zip"
                   aria-describedby="field-export-help @error('export') field-export-error @enderror"
                   @error('export') aria-invalid="true" @enderror
                   @disabled(! $available)>
            <p class="help" id="field-export-help">The ZIP file made by Settings &gt; Export in the install you are moving from. This server accepts files up to {{ $uploadLimit }}.</p>
            @error('export')
                <p class="error" id="field-export-error">{{ $message }}</p>
            @enderror
        </div>

        <details class="disclosure server-help">
            <summary>On a server</summary>
            <p><code>php artisan anvil:export</code>, run in the install you are moving from, makes the same file.</p>
        </details>

        <div class="cluster">
            <a class="button secondary" href="{{ route('install.owner') }}">Back</a>
            <button type="submit" class="button primary" @disabled(! $available)>Import</button>
        </div>
    </form>
@endsection
