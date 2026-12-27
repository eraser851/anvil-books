{{--
    What the account holds on a run's date, these payments, and what is left after them
    (mockups/books-0.11, BM285 and BM286); of a card, what is owed on it.
      account        App\Models\LedgerAccount
      date           the run's date
      before, after  in cents, a debit above zero
--}}
@use('App\Http\Bills\SettlementQuestion')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@php
    $card = SettlementQuestion::isCard($account);
    $side = $card ? -1 : 1;
@endphp
<dl class="figure-rows doc-totals">
    <div><dt>{{ ExpenseWords::account($account) }}{{ $card ? ', owed' : '' }} on <time datetime="{{ $date }}">{{ Figures::words($date) }}</time></dt><dd>{{ Settling::plain($side * $before) }}</dd></div>
    <div><dt>These payments</dt><dd>{{ Settling::plain($side * ($after - $before)) }}</dd></div>
    <div class="total-fig"><dt>{{ $card ? 'Owed after them' : 'Left after them' }}</dt><dd>{{ Settling::plain($side * $after) }}</dd></div>
</dl>
