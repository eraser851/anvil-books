{{--
    How much of the document's amount its lines place, under them (mockups/books-0.8, BM132 to
    BM143; mockups/books-0.11, BM275): the amount, the lines, what is left, and that in words.
      placed  App\Http\Expenses\ExpenseForm::placed()
      amount  what the amount is called: "Payment", "Refund", "Bill"
      button  the words of the button that records it
--}}
@use('Anvil\Ui\Icon')
@use('App\Http\Sales\Settling')
@php
    $amountWord = strtolower($amount);
    $allPlaced = $placed['left'] === 0 && $placed['payment'] > 0 && ! $placed['unread'];
    $nothingYet = $placed['payment'] === null && $placed['lines'] === 0 && ! $placed['unread'];
    $state = 'Lines add up to '.Settling::words($placed['lines']).': '.match (true) {
        $placed['left'] === null => "give the amount of the {$amountWord}.",
        $placed['left'] === 0 => 'nothing left to place.',
        $placed['left'] > 0 => Settling::words($placed['left']).' left to place.',
        default => Settling::words(-$placed['left'])." more than the {$amountWord}.",
    }.($placed['unread'] ? ' A line\'s amount can\'t be read.' : '');
@endphp
<div @class(['balance-bar', 'ok' => $allPlaced, 'off' => ! $nothingYet && ! $allPlaced])>
    <dl>
        <div class="fig"><dt>{{ $amount }}</dt><dd>@if ($placed['payment'] === null)<span aria-hidden="true">—</span><span class="visually-hidden">No amount yet</span>@else{{ Settling::plain($placed['payment']) }}@endif</dd></div>
        <div class="fig"><dt>Lines</dt><dd>{{ Settling::plain($placed['lines']) }}</dd></div>
        <div class="fig"><dt>Left to place</dt><dd>@if ($placed['left'] === null)<span aria-hidden="true">—</span><span class="visually-hidden">No amount yet</span>@else{{ Settling::plain($placed['left']) }}@endif</dd></div>
    </dl>
    <p class="state">{{ Icon::svg($allPlaced ? 'check' : 'alert') }}<span>{{ $nothingYet ? 'No amounts yet.' : $state }}</span></p>
</div>
<p class="server-note">Worked out when you choose Update totals or {{ $button }}.</p>
