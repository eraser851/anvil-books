@extends('anvil-ui::layouts.split')

@section('title', 'Database')

@section('content')
    @if ($chosenByEnvironment)
        <form method="post" action="{{ route('install.database.store') }}" class="stack-lg">
            @csrf

            @include('anvil-platform::install.partials.heading', ['step' => 'database', 'title' => 'Database'])

            <div class="notice info" role="status">
                <strong>Already chosen: {{ $environmentLabel }}</strong>
                This installation's environment names its database (the desktop app does this for you), so there is nothing to choose here. When you finish setup, the tables are created in it and your account is saved there.
            </div>

            <div class="cluster">
                <a class="button secondary" href="{{ route('install.welcome') }}">Back</a>
                <button type="submit" class="button primary">Continue</button>
            </div>
        </form>
    @else
        <form method="post" action="{{ route('install.database.store') }}" class="stack-lg" novalidate>
            @csrf

            {{--
                Pressing Enter in a field uses the first submit button in the form. This one is
                hidden and is the same as "Continue", so Enter never runs "Test connection" by accident.
            --}}
            <button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true">Continue</button>

            @include('anvil-platform::install.partials.heading', ['step' => 'database', 'title' => 'Database'])

            @if (is_array($connection))
                @php
                    $titles = ['success' => 'Connected', 'danger' => 'The test did not work', 'info' => 'Nothing to test'];
                    $level = array_key_exists($connection['level'], $titles) ? $connection['level'] : 'info';
                @endphp
                <div class="notice {{ $level }}" role="{{ $level === 'danger' ? 'alert' : 'status' }}">
                    <strong>{{ $titles[$level] }}</strong>
                    {{ $connection['message'] }}
                </div>
            @endif

            @include('anvil-platform::install.partials.errors', ['fields' => ['driver' => 'field-driver-sqlite']])

            <fieldset class="field" aria-describedby="field-driver-help @error('driver') field-driver-error @enderror">
                <legend>Where should your data be kept?</legend>
                <div class="choice-row">
                    @foreach (['sqlite' => 'SQLite', 'mysql' => 'MySQL', 'mariadb' => 'MariaDB'] as $key => $label)
                        <label class="choice">
                            <input type="radio" name="driver" id="field-driver-{{ $key }}" value="{{ $key }}" @checked($values['driver'] === $key)>
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                </div>
                <p class="help" id="field-driver-help">SQLite keeps everything in one file and suits one person on one computer. Choose MySQL 8 or MariaDB 11.8 if several people will use this site.</p>
                @error('driver')
                    <p class="error" id="field-driver-error">{{ $message }}</p>
                @enderror
            </fieldset>

            <section class="stack" aria-labelledby="sqlite-title">
                <h2 id="sqlite-title">If you chose SQLite</h2>
                <x-anvil-ui::field name="file" label="File name" :value="$values['file']" spellcheck="false" autocomplete="off"
                         help="The file is kept in the data folder. Use letters, numbers, dots, dashes or underscores, and end it with .sqlite." />
            </section>

            <section class="stack" aria-labelledby="server-title">
                <h2 id="server-title">If you chose MySQL or MariaDB</h2>
                <div class="form-grid">
                    <x-anvil-ui::field name="host" label="Host" :value="$values['host']" spellcheck="false" autocomplete="off"
                             help="Often localhost. Your web host will tell you." />
                    <x-anvil-ui::field name="port" label="Port" type="text" inputmode="numeric" :value="$values['port']" autocomplete="off"
                             help="Usually 3306. Ports below 1024 are not accepted." />
                    <x-anvil-ui::field name="database" label="Database name" :value="$values['database']" spellcheck="false" autocomplete="off" />
                    <x-anvil-ui::field name="username" label="User name" :value="$values['username']" spellcheck="false" autocomplete="off" />
                </div>
                @php
                    $passwordHelp = $passwordSaved
                        ? 'A password is saved for this setup. Leave this empty to keep it.'
                        : 'It is saved in the settings file in the data folder, which only this site can read. It is never shown again.';
                @endphp
                <x-anvil-ui::field name="password" label="Password" type="password" :secret="true" :optional="true" autocomplete="off" :help="$passwordHelp" />
                <div class="cluster">
                    <button type="submit" class="button secondary" formaction="{{ route('install.database.test') }}">Test connection</button>
                    <span class="help">Tries to connect with these details. Nothing is created or changed.</span>
                </div>
            </section>

            <div class="cluster">
                <a class="button secondary" href="{{ route('install.welcome') }}">Back</a>
                <button type="submit" class="button primary">Continue</button>
            </div>
        </form>
    @endif
@endsection
