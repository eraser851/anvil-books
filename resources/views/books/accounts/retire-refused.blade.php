@extends('anvil-ui::layouts.app')

{{--
    An account that wasn't retired (AccountsController@retire; mockups/books-0.6,
    account-retire).
      account  App\Models\LedgerAccount
      refused  App\Ledger\Refused
      today    the balance's date
      balance  its balance today, on its own side
--}}

@use('App\Http\Books\Figures')
@use('App\Ledger\Chart')

@section('title', 'Retire '.$account->code.' '.$account->name)
@section('eyebrow', 'Accounts')
@section('heading', $account->code.' '.$account->name)

@section('content')
    <div class="stack-lg">
        @foreach ($refused->refusals() as $refusal)
            @php([$first, $rest] = array_pad(explode('. ', $refusal->sentence, 2), 2, ''))
            <div class="notice danger" role="alert"><strong>{{ $first }}.</strong> {{ $rest }}</div>
        @endforeach
        <section class="panel" aria-labelledby="acc-{{ $account->id }}">
            <div class="panel-heading"><div><p class="eyebrow">{{ Chart::SUBTYPE_LABELS[$account->subtype] }}</p><h2 id="acc-{{ $account->id }}">{{ $account->code }} {{ $account->name }}</h2></div></div>
            <dl class="figure-rows">
                <div><dt>Type</dt><dd>{{ Chart::TYPE_LABELS[$account->type] }}</dd></div>
                <div><dt>Subtype</dt><dd>{{ Chart::SUBTYPE_LABELS[$account->subtype] }}</dd></div>
                <div><dt>Balance on {{ Figures::words($today) }}</dt><dd>{{ Figures::money($balance) }}</dd></div>
            </dl>
            <div class="cluster card-foot">
                @can('post-entries')<a class="button primary" href="{{ route('journal.create') }}">New journal entry</a>@endcan
                <a class="button secondary" href="{{ route('reports.ledger', ['account' => $account->id]) }}">General ledger</a>
                <a class="button secondary" href="{{ route('accounts.edit', $account) }}">Back to the account</a>
            </div>
        </section>
    </div>
@endsection
