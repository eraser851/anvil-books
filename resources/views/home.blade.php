@extends('anvil-ui::layouts.app')

{{--
    Home (HomeController): where the books stand, then the first steps. The business's
    name is in the top line, so the title is the page's own name, as the mockups draw it.
      entries        how many entries are posted
      accounts       how many accounts the chart has
      closedThrough  the date the books are closed through (YYYY-MM-DD), or null
      steps          the first steps: title, text, route, button, exists (whether its page does)
      stepsWaiting   whether a step's page is not built yet
--}}

@use('Anvil\Ui\Icon')
@use('App\Ledger\Dates')

@section('title', 'Home')
@section('heading', 'Home')

@section('content')
    @if ($entries === 0)
        <p class="page-lead">Setup is done. Three steps start the books.</p>
    @endif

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

        {{-- Only the owner is reminded, and only while backups need something (see HomeController). --}}
        @include('anvil-platform::partials.backup-reminder', ['reminder' => $backupReminder])

        <div class="stat-strip" role="list">
            <div role="listitem">
                <p>{{ Icon::svg('journal', 'stat-icon') }}Entries</p>
                @if ($entries === 0)
                    <strong class="word">None yet</strong>
                    <span class="stat-note">Nothing is posted until you choose Post</span>
                @else
                    <strong>{{ number_format($entries) }}</strong>
                    <span class="stat-note">{{ $entries === 1 ? 'entry posted' : 'entries posted' }}</span>
                @endif
            </div>
            <div role="listitem">
                <p>{{ Icon::svg('accounts', 'stat-icon') }}Chart of accounts</p>
                @if ($accounts === 0)
                    <strong class="word">No accounts yet</strong>
                    <span class="stat-note">Import a chart, or add accounts one at a time</span>
                @else
                    <strong>{{ number_format($accounts) }}</strong>
                    <span class="stat-note">{{ $accounts === 1 ? 'account, ready to use' : 'accounts, ready to use' }}</span>
                @endif
            </div>
            <div role="listitem">
                <p>{{ Icon::svg('lock', 'stat-icon') }}Closed through</p>
                @if ($closedThrough === null)
                    <strong class="word">Nothing closed yet</strong>
                    <span class="stat-note">You close the books at a month end</span>
                @else
                    <strong class="word"><time datetime="{{ $closedThrough }}">{{ Dates::words($closedThrough) }}</time></strong>
                    <span class="stat-note">Nothing on or before it changes</span>
                @endif
            </div>
        </div>

        <section class="panel" aria-labelledby="start">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">First steps</p>
                    <h2 id="start">Start your books</h2>
                </div>
            </div>
            <ol class="steps-list">
                @foreach ($steps as $step)
                    <li>
                        <span class="step-text"><strong>{{ $step['title'] }}</strong><span>{{ $step['text'] }}</span></span>
                        @if ($step['exists'])
                            <a class="button {{ $loop->first ? 'primary' : 'secondary' }}" href="{{ route($step['route']) }}">{{ $step['button'] }}</a>
                        @endif
                    </li>
                @endforeach
            </ol>
            @if ($stepsWaiting)
                <div class="notice info card-foot" role="status">
                    <strong>Pre-release</strong>
                    The pages for these steps (the journal, accounts, contacts and reports) come in the next versions. Each step gets its button when its page is ready. Setup, sign-in and Settings work now.
                </div>
            @endif
        </section>
    </div>
@endsection
