{{--
    A vendor's bills, and what paid and credited them (mockups/books-0.11, BM305): on its page,
    before what the page had already. What is still owed, or left as credit, is listed whatever the
    dates, so each foot is what the lines above it come to.
      vendor, today, from, to
      page  App\Bills\VendorPage::on(): bills, settlements, owed_minor, held_minor
--}}
@use('App\Bills\Payables')
@use('App\Http\Bills\BillWords')
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Models\VendorCredit')
@use('App\Models\VendorCreditRefund')
@php
    $elsewhere = static fn (array $dates): bool => array_filter($dates, static fn (string $date): bool => $date < $from || $date > $to) !== [];
    $page_of = static fn (array $row): string => $row['type'] === VendorCredit::DOCUMENT_TYPE ? route('expenses.bills.credits.show', $row['id']) : ExpenseWords::page($row['type'], $row['id']);
@endphp
<section class="panel" aria-labelledby="vd-bills">
    <div class="panel-heading"><div><p class="eyebrow">Newest first, voids shown</p><h2 id="vd-bills">Bills</h2></div></div>
    @if ($page['bills'] === [])
        <p>No bill of {{ $vendor->name }} is dated in these dates, and none is open.</p>
    @else
        <table class="amount-table rtable">
            <caption class="visually-hidden">The bills of {{ $vendor->name }}, newest first</caption>
            <thead><tr><th scope="col">Bill</th><th scope="col">Bill date</th><th scope="col">Due</th><th scope="col" class="num">Total</th><th scope="col" class="num">Owed</th><th scope="col">Status</th></tr></thead>
            <tbody>
                @foreach ($page['bills'] as $bill)
                    <tr @if ($bill['status'] === Payables::STATUS_VOID) class="is-void" @endif>
                        <td class="lead"><a class="entry-no" href="{{ route('expenses.bills.show', $bill['bill_id']) }}">{{ $bill['label'] }}</a>@if ($bill['number'] !== null) <span class="doc-ref">{{ $bill['number'] }}</span>@endif @if ($bill['carried_in']) <span class="chip">Carried in</span>@endif</td>
                        <td data-label="Bill date"><time datetime="{{ $bill['bill_date'] }}">{{ Figures::short($bill['bill_date']) }}</time></td>
                        <td data-label="Due"><time datetime="{{ $bill['due_date'] }}">{{ Figures::short($bill['due_date']) }}</time></td>
                        <td class="num main-amount" data-label="Total">{{ Settling::plain($bill['total_minor']) }}</td>
                        <td class="num" data-label="Owed">{{ Settling::plain($bill['owed_minor']) }}</td>
                        <td data-label="Status"><span class="chip {{ BillWords::CHIPS[$bill['status']] }}">{{ $bill['status_label'] }}</span></td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot><tr class="total-row"><td class="full">Owed on <time datetime="{{ $today }}">{{ Figures::short($today) }}</time></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="num main-amount" data-label="Owed">{{ Settling::plain($page['owed_minor']) }}</td><td class="hide-phone"></td></tr></tfoot>
        </table>
        @if ($elsewhere(array_column($page['bills'], 'bill_date')))
            <p class="sign-rule">An open bill is listed whatever its date.</p>
        @endif
    @endif
</section>
<section class="panel" aria-labelledby="vd-pay">
    <div class="panel-heading"><div><p class="eyebrow">Voids shown</p><h2 id="vd-pay">Payments and credits</h2></div></div>
    @if ($page['settlements'] === [])
        <p>No bill payment and no vendor credit is dated in these dates, and nothing is left as credit.</p>
    @else
        @php($refunded = array_filter($page['settlements'], static fn (array $row): bool => $row['type'] === VendorCreditRefund::DOCUMENT_TYPE) !== [])
        <table class="amount-table rtable">
            <caption class="visually-hidden">Payments of bills and vendor credits, oldest first</caption>
            <thead><tr><th scope="col">Date</th><th scope="col">Document</th><th scope="col">{{ $refunded ? 'Paid from or into' : 'Paid from' }}</th><th scope="col" class="num">Amount</th><th scope="col" class="num">Left as credit</th></tr></thead>
            <tbody>
                @foreach ($page['settlements'] as $row)
                    @php($how = $row['type'] === VendorCredit::DOCUMENT_TYPE ? (string) $row['number'] : ExpenseWords::method($row['method'], $row['reference']))
                    <tr @if ($row['void_date'] !== null) class="is-void" @endif>
                        <td data-label="Date"><time datetime="{{ $row['date'] }}">{{ Figures::short($row['date']) }}</time></td>
                        <td class="lead"><a class="entry-no" href="{{ $page_of($row) }}">{{ $row['label'] }}</a>@if ($how !== '') <span class="doc-ref">{{ $how }}</span>@endif @if ($row['carried_in']) <span class="chip">Carried in</span>@endif @if ($row['void_date'] !== null)<div class="chips"><span class="chip off">Void {{ Figures::short($row['void_date']) }}</span></div>@endif</td>
                        <td data-label="{{ $row['type'] === VendorCreditRefund::DOCUMENT_TYPE ? 'Paid into' : 'Paid from' }}">{{ $row['account'] === null ? 'No money moved' : ExpenseWords::account($row['account']) }}</td>
                        <td class="num main-amount" data-label="Amount">{{ Settling::plain($row['amount_minor']) }}</td>
                        <td class="num" data-label="Left as credit">{{ $row['left_minor'] === null ? '' : Settling::plain($row['left_minor']) }}</td>
                    </tr>
                @endforeach
            </tbody>
            @if ($page['held_minor'] !== 0)
                <tfoot><tr class="total-row"><td class="full">Left as credit on <time datetime="{{ $today }}">{{ Figures::short($today) }}</time></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="hide-phone"></td><td class="num main-amount" data-label="Left as credit">{{ Settling::plain($page['held_minor']) }}</td></tr></tfoot>
            @endif
        </table>
        @if ($page['held_minor'] !== 0)
            @can('record-expenses')
                <div class="cluster facts-note"><a class="button secondary small" href="{{ route('expenses.bills.credits.use', ['vendor' => $vendor->id]) }}">Use this credit</a><a class="button secondary small" href="{{ route('expenses.bills.refunds.create', ['vendor' => $vendor->id]) }}">Record it refunded</a></div>
            @endcan
        @endif
        @if ($refunded || $elsewhere(array_column($page['settlements'], 'date')))
            <p class="sign-rule">@if ($refunded)A credit refunded is a minus: money the vendor paid back. @endif @if ($elsewhere(array_column($page['settlements'], 'date')))What still has credit left is listed whatever its date.@endif</p>
        @endif
    @endif
</section>
