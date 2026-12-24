@extends('anvil-ui::layouts.app')

{{--
    Choosing a statement file (ImportFileController; mockups/books-0.9, import-choose and the refused-* sheets).
      accounts  list of App\Models\LedgerAccount with a bank start
      chosen    the id chosen, as text
      limits    how large a file may be, and what this server takes
      title     what the summary says when something was refused
      problems  App\Http\Books\Problems
--}}

@use('App\Http\Banking\BankPages')

@section('title', 'Import a file')
@section('eyebrow', 'Bank')
@section('heading', 'Import a file')

@section('content')
    <p class="page-lead">A statement file you downloaded from the bank or the card company.</p>
    <div class="stack-lg bank">
        @include('bank.partials.news')
        @include('books.partials.problems', ['title' => $title])
        @if ($accounts === [])
            <section class="panel" aria-labelledby="i-none">
                <div class="panel-heading"><div><p class="eyebrow">First</p><h2 id="i-none">No account is started yet</h2></div></div>
                <p>An account's bank lines are kept from its bank start on, so a file can be read once the account has one.</p>
                <div class="cluster form-actions"><a class="button primary" href="{{ route('bank') }}">Start an account</a></div>
            </section>
        @else
            <form method="post" action="{{ route('bank.import.offer') }}" enctype="multipart/form-data" class="panel" novalidate aria-label="Import a file">
                @csrf
                <div class="form-grid">
                    <div class="field"><label for="i-account">Account</label><select id="i-account" name="account" {!! $problems->attributesWithHelp('i-account') !!}>
                        @if (count($accounts) > 1 || $chosen !== '' || $problems->field('i-account') !== null)<option value="">Choose an account</option>@endif
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}" @selected((string) $account->id === $chosen)>{{ BankPages::account($account) }}</option>
                        @endforeach
                    </select><p class="help" id="i-account-help">One account a file. An account is listed once it is started.</p>@include('books.partials.field-error', ['id' => 'i-account'])</div>
                    <div class="field"><label for="i-file">Statement file</label><input type="file" id="i-file" name="file" {!! $problems->attributesWithHelp('i-file') !!}><p class="help" id="i-file-help">Accepted: CSV and other separated text, OFX and QFX. {{ $limits }}</p>@include('books.partials.field-error', ['id' => 'i-file'])</div>
                </div>
                <div class="cluster form-actions"><button type="submit" class="button primary">Read the file</button><a class="button secondary" href="{{ route('bank') }}">Cancel</a></div>
                <p class="help">Reading brings nothing in. You see every line first, and choose.</p>
            </form>
        @endif
        <section class="panel" aria-labelledby="i-words">
            <div class="panel-heading"><div><p class="eyebrow">Words</p><h2 id="i-words">What Anvil Books reads, and keeps</h2></div></div>
            <ul class="defs">
                <li><strong>Which download.</strong> CSV works with nearly every bank. OFX and QFX carry the bank's own id for each line, so a line is recognized for certain. Keep to one kind for an account.</li>
                <li><strong>Posted lines only.</strong> Where the bank offers a choice, leave out what is still pending: its words and amount can change.</li>
                <li><strong>What is kept.</strong> The file is not kept. While you are between these steps it waits in the data folder, out of exports and backups, for up to 24 hours. What stays is its name, size, fingerprint, dates and the bank's balance, and every line in the bank's own words, which backups and exports carry. Nothing leaves this install.</li>
                <li><strong>Numbers in the bank's words.</strong> A run of 12 to 19 digits, such as a card's number, is shown with its last four only. The line itself keeps the bank's text.</li>
            </ul>
        </section>
    </div>
@endsection
