{{--
    A posted entry's lines (or a reversal's, turned around), with their totals.
      lines    code, account, contact, debit, credit, memo
      caption  the table's caption
--}}
@use('Anvil\Core\Money')
@use('App\Http\Books\Figures')
<table class="amount-table rtable">
    <caption class="visually-hidden">{{ $caption }}</caption>
    <thead><tr><th scope="col">Account</th><th scope="col">Contact</th><th scope="col" class="num">Debit</th><th scope="col" class="num">Credit</th></tr></thead>
    <tbody>
        @foreach ($lines as $line)
            <tr><td class="lead"><span class="code">{{ $line['code'] }}</span> {{ $line['account'] }}</td><td data-label="Contact" class="full">{{ $line['contact'] }}</td><td class="num" data-label="Debit">{{ Figures::cell($line['debit']) }}</td><td class="num" data-label="Credit">{{ Figures::cell($line['credit']) }}</td></tr>
        @endforeach
    </tbody>
    <tfoot><tr class="total-row"><td class="full">Totals</td><td class="hide-phone"></td><td class="num" data-label="Debit">{{ Money::sum(array_column($lines, 'debit'))->plain() }}</td><td class="num" data-label="Credit">{{ Money::sum(array_column($lines, 'credit'))->plain() }}</td></tr></tfoot>
</table>
