@extends('anvil-ui::layouts.app')

{{--
    "Record these 2 payments?" (BillPaymentRunsController; mockups/books-0.11, BM286
    record-payments-question): one payment for each vendor, each with its check number, which can be
    changed here.
      form         App\Http\Bills\RunForm
      problems     App\Http\Books\Problems: a number that can't be kept
      payments     as App\Bills\BillPaymentRuns::preview() gives them
      references   what each number's box holds, by the payment's place
      account      the account they are paid from; payables: the payables account
      total, before, after  in cents
      told         a mark of what is pointed out, sent back so it is said once
      lines        the two sides of all of it, to say in one sentence
      posts        the lines it posts (invoicing.partials.posts)
--}}

@use('App\Http\Bills\SettlementQuestion')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')

@php
    $count = count($payments);
    $isCheck = $form->method === 'check';
    $title = $count === 1 ? 'Record this payment?' : "Record these {$count} payments?";
    $number = $isCheck ? 'Check number' : 'Reference';
    $suggests = in_array(true, array_map(static fn (array $of): bool => $of['suggested_check'] !== null, $payments), true);
    $entries = [1 => 'The entry', 2 => 'The two entries', 3 => 'The three entries'][$count] ?? "The {$count} entries";
@endphp

@section('title', $title)
@section('eyebrow', 'Record bill payments')
@section('heading', $title)

@section('content')
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The payments weren\'t recorded.'])
        <section class="panel" aria-labelledby="cf-what">
            <h2 id="cf-what" class="visually-hidden">What it does</h2>
            <form method="post" action="{{ route('expenses.bills.payments.run.store') }}" novalidate aria-label="{{ $title }}">
                @csrf
                {{-- Enter in a number asks again and records nothing: the first button of a form is the one Enter presses. --}}
                <button type="submit" name="step" value="ask" hidden tabindex="-1">Show it again</button>
                @foreach ($form->hidden() as $name => $value)
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endforeach
                <input type="hidden" name="told" value="{{ $told }}">
                @foreach ($payments as $of)
                    <input type="hidden" name="suggested[{{ $of['contact']->id }}]" value="{{ $of['suggested_check'] }}">
                    @foreach ($of['bills'] as $paid)
                        <input type="hidden" name="owed[{{ $paid['bill']->id }}]" value="{{ $paid['amount_minor'] }}">
                    @endforeach
                @endforeach
                <dl class="entry-facts">
                    <div><dt>Date</dt><dd><time datetime="{{ $form->date }}">{{ Figures::words($form->date) }}</time></dd></div>
                    <div><dt>Paid from</dt><dd>{{ ExpenseWords::account($account) }}</dd></div>
                    <div><dt>Method</dt><dd>{{ ExpenseWords::method($form->method, null) }}</dd></div>
                </dl>
                <table class="amount-table rtable apply-table">
                    <caption class="visually-hidden">The payments, one for each vendor, by name</caption>
                    <thead><tr><th scope="col">Vendor</th><th scope="col">Bills</th><th scope="col" class="num">Amount</th><th scope="col" class="num">{{ $number }}</th></tr></thead>
                    <tbody>
                        @foreach ($payments as $index => $of)
                            <tr @class(['bad' => $problems->field("ck-{$index}") !== null])><td class="lead">{{ $of['contact']->name }}</td><td data-label="Bills">@foreach ($of['bills'] as $paid)<a class="entry-no" href="{{ route('expenses.bills.show', $paid['bill']) }}">{{ $paid['bill']->label() }}</a>@if (! $loop->last), @endif @endforeach</td><td class="num main-amount" data-label="Amount">{{ Settling::plain($of['amount_minor']) }}</td><td class="c-apply"><label for="ck-{{ $index }}">{{ $number }}<span class="visually-hidden"> for {{ $of['contact']->name }}</span></label><input id="ck-{{ $index }}" class="amount-in" name="check[{{ $of['contact']->id }}]" @if ($isCheck) inputmode="numeric" @endif autocomplete="off" maxlength="100" value="{{ $references[$index] }}" {!! $problems->attributes("ck-{$index}") !!}>@include('books.partials.field-error', ['id' => "ck-{$index}", 'class' => 'cell-error'])</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="total-row"><td class="full">{{ Figures::count($count, 'payment', 'payments') }}</td><td class="hide-phone"></td><td class="num main-amount" data-label="Amount">{{ Settling::plain($total) }}</td><td class="hide-phone"></td></tr></tfoot>
                </table>
                @if ($isCheck)
                    <p class="help">{{ $suggests ? 'The next numbers after the check dated latest from '.ExpenseWords::account($account).'. Change them to the numbers on the checks you wrote.' : 'Give the numbers on the checks you wrote.' }} A number already used on this account is pointed out, not refused.</p>
                @endif
                @include('expenses.bills.payments.run-balance', ['date' => $form->date])
                <ul class="defs">
                    @foreach ($payments as $of)
                        @foreach ($of['notices'] as $notice)
                            <li>{{ $of['contact']->name }}: {{ $notice }}</li>
                        @endforeach
                    @endforeach
                    <li>Nothing is sent and nobody is paid by Anvil Books: these are payments you make.</li>
                    @if ($count > 1)<li>Each payment is recorded on its own. If one can't be recorded, the others stand, and the next page names it and says why.</li>@endif
                    <li><strong>{{ $count === 1 ? 'It posts' : 'They post' }} to the books on {{ Figures::words($form->date) }}: {{ SettlementQuestion::moved($lines) }}.</strong></li>
                </ul>
                <div class="cluster form-actions">
                    <button type="submit" class="button primary" name="step" value="confirm">Record {{ Figures::count($count, 'payment', 'payments') }}</button>
                    <button type="submit" class="button secondary" name="step" value="edit">Back to the bills, as ticked</button>
                </div>
            </form>
        </section>
        <section class="panel" aria-labelledby="cf-posts">
            <div class="panel-heading"><div><p class="eyebrow">What it posts</p><h2 id="cf-posts">{{ $entries }}, line by line</h2></div></div>
            @include('invoicing.partials.posts', ['rows' => $posts, 'caption' => 'The lines it posts'])
        </section>
    </div>
@endsection
