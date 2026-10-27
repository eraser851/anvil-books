@extends('anvil-ui::layouts.split')

{{--
    The review page. The database and the owner have their rows here; each of the
    product's own steps draws its row from its own view (SetupStep::reviewView()).
    That loop starts its lines, so the rows keep the table's indentation.
--}}

@section('title', 'Review and finish')

@section('content')
    <form method="post" action="{{ route('install.finish') }}" class="stack-lg">
        @csrf

        @include('anvil-ui::partials.illustration', ['name' => 'setup-done'])

        @include('anvil-platform::install.partials.heading', ['step' => 'done', 'title' => 'Review and finish'])

        @error('finish')
            <div class="notice danger" role="alert">
                <strong>Setup could not finish</strong>
                {{ $message }}
            </div>
        @enderror

        <div class="table-wrap">
            <table class="table-stack">
                <caption class="visually-hidden">Your answers</caption>
                <tbody>
                    <tr>
                        <th scope="row">Database</th>
                        <td>
                            @if ($chosenByEnvironment)
                                {{ $environmentLabel }}, as named by this installation's environment
                            @elseif ($database['driver'] === 'sqlite')
                                SQLite, in the file {{ $database['file'] }} in the data folder
                            @else
                                {{ $database['driver'] === 'mariadb' ? 'MariaDB' : 'MySQL' }} on {{ $database['host'] }}, port {{ $database['port'] }}, database {{ $database['database'] }}, user {{ $database['username'] }}
                                <br><span class="muted">{{ isset($database['secret']) ? 'Password: saved' : 'Password: none' }}</span>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Owner</th>
                        <td>{{ $owner['name'] }}<br><span class="muted">{{ $owner['email'] }}</span></td>
                    </tr>
@foreach ($steps as $step)
                    @include($step['view'], ['answers' => $step['answers']])
@endforeach
                </tbody>
            </table>
        </div>

        <div class="notice info">
            <strong>What finishing does</strong>
            It creates the application's tables in the database, creates your account there, and saves these answers in the data folder. Then you sign in.{{ $finishingNotes }}
        </div>

        <div class="cluster">
            <a class="button secondary" href="{{ route($back) }}">Back</a>
            <button type="submit" class="button primary">Finish setup</button>
        </div>
    </form>
@endsection
