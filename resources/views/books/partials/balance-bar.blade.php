{{--
    The running totals under an entry's lines: debits, credits, the difference, and
    whether they balance. The page script keeps it in step as amounts are typed;
    without it, "Update totals" sends the form back.
      totals  ['debits' => Money, 'credits' => Money, 'difference' => Money]
--}}
@use('Anvil\Ui\Icon')
@use('App\Http\Books\EntryForm')
@php
    $nothingYet = $totals['debits']->isZero() && $totals['credits']->isZero();
    $balanced = ! $nothingYet && $totals['difference']->isZero();
@endphp
<div @class(['balance-bar', 'ok' => $balanced, 'off' => ! $nothingYet && ! $balanced]) aria-live="polite" data-balance-bar data-symbol="{{ $totals['debits']->currency()->symbol }}">
    <dl>
        <div class="fig"><dt>Debits</dt><dd data-key="debits">{{ $totals['debits']->plain() }}</dd></div>
        <div class="fig"><dt>Credits</dt><dd data-key="credits">{{ $totals['credits']->plain() }}</dd></div>
        <div class="fig"><dt>Difference</dt><dd data-key="difference">{{ $totals['difference']->plain() }}</dd></div>
    </dl>
    <p class="state"><span data-state-icon="ok" @if (! $balanced) hidden @endif>{{ Icon::svg('check') }}</span><span data-state-icon="off" @if ($balanced) hidden @endif>{{ Icon::svg('alert') }}</span><span data-key="state">{{ $nothingYet ? 'No amounts yet.' : EntryForm::balanceSentence($totals['debits'], $totals['credits']) }}</span></p>
</div>
