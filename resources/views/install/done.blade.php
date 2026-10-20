@extends('layouts.plain')

@section('title', 'Review and finish')

@section('content')
    <form method="post" action="{{ route('install.finish') }}" class="stack-lg">
        @csrf

        @include('install.partials.heading', ['step' => 'done', 'title' => 'Review and finish'])

        @error('finish')
            <div class="notice danger" role="alert">
                <strong>Setup could not finish</strong>
                {{ $message }}
            </div>
        @enderror

        <div class="table-wrap">
            <table>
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
                    <tr>
                        <th scope="row">Business</th>
                        <td>
                            {{ $business['name'] }}
                            <br><span class="muted">{{ $business['address'] ?? 'No address given' }}</span>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Chart of accounts</th>
                        <td>{{ $chart }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="notice info">
            <strong>What finishing does</strong>
            It creates the application's tables in the database, creates your account there, and saves these answers in the data folder. Then you sign in. The chart of accounts will be created in a later version.
        </div>

        <div class="cluster">
            <a class="button secondary" href="{{ route('install.chart') }}">Back</a>
            <button type="submit" class="button primary">Finish setup</button>
        </div>
    </form>
@endsection
