@extends('anvil-ui::layouts.app')

@use('Anvil\Core\Product')

{{--
    Settings > Export: download everything in this install as one ZIP file, and
    how to move it to another install.

    Given by ExportController:
      available  false when PHP has no zip support (the zip extension)
--}}

@section('title', 'Export')
@section('eyebrow', 'Settings')
@section('heading', 'Export')

@section('content')
    <div class="stack-lg">
        @error('export')
            <div class="notice danger" role="alert">
                <strong>The export could not be made</strong>
                {{ $message }}
            </div>
        @enderror

        <section class="panel" aria-labelledby="download-title">
            <div class="panel-heading">
                <div>
                    <h2 id="download-title">Download an export</h2>
                </div>
            </div>

            <div class="stack">
                <p>An export is one ZIP file with everything in this install. Use it to keep a copy, or to move to another install of the same version, for example from the desktop app to a web host.</p>

                <p>It holds your accounts (names, email addresses and password hashes), all of your {{ Product::word('organization') }} data, the {{ Product::word('organization') }} name and address, and your logo and accent color if you set them. It does not hold the database settings or the database password, and it leaves out sessions, caches and queued work, which belong to one install.</p>

                <div class="notice warning" role="note">
                    <strong>Keep it like a backup</strong>
                    The file holds the password hashes of every account and all of your {{ Product::word('organization') }} data. Anyone who has it can try to guess the passwords on their own computer. Keep it private, do not send it by email or leave it in a shared or public folder, and delete the copies you no longer need.
                </div>

                @unless ($available)
                    <div class="notice warning" role="status">
                        <strong>Exports cannot be made here</strong>
                        PHP on this server has no zip support (the zip extension), so a ZIP file cannot be made.
                    </div>
                @endunless

                <form method="post" action="{{ route('export.download') }}" class="stack" novalidate>
                    @csrf

                    <div class="cluster">
                        <button type="submit" class="button primary" @disabled(! $available)>Download an export</button>
                    </div>
                </form>

                <p class="help">Making the file can take a moment on a big install.</p>
            </div>
        </section>

        <section class="panel" aria-labelledby="move-title">
            <div class="panel-heading">
                <div>
                    <h2 id="move-title">Move to another install</h2>
                </div>
            </div>

            <div class="stack">
                <ol>
                    <li>Install the same version of {{ config('anvil.name') }} where you want to move, and start its setup.</li>
                    <li>On its setup pages, after you have chosen the database, choose to import an export instead of creating an account.</li>
                    <li>Sign in there with an account from this install.</li>
                </ol>

                <p class="muted">An import only goes into an install that has no data yet, so it can never merge into or overwrite someone's {{ Product::word('data') }}. It refuses a file from a different version, and a file that was damaged or changed after it was made. If an import fails, nothing is imported.</p>
            </div>
        </section>

        <details class="disclosure server-help">
            <summary>On a server</summary>
            <div class="stack-sm">
                <p><code>php artisan anvil:export</code> makes the same file, in the exports folder of the data folder.</p>
                <p>Where you are moving to, <code>php artisan anvil:import</code> with the file does what its setup pages do.</p>
            </div>
        </details>
    </div>
@endsection
