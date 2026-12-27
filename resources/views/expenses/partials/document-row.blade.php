{{--
    A document's row in the expenses list and on a vendor's page (mockups/books-0.8, BM128 to BM131
    and BM179).
      row    one of App\Expenses\ExpenseList's rows
      names  whether the row names its vendor
    A payment of bills or a refund of a vendor's credit takes no receipt. A payment of bills has no account of its own:
    its words lead to the vendor's bills.
--}}
@use('App\Http\Books\Figures')
@use('App\Http\Expenses\ExpenseWords')
@use('App\Http\Sales\Settling')
@use('App\Models\BillPayment')
@use('App\Models\Expense')
@use('App\Models\VendorCreditRefund')
@use('App\Support\BooksIcons')
@php($how = ExpenseWords::method($row['method'], $row['reference']))
<tr @if ($row['void_date'] !== null) class="is-void" @endif>
    <td data-label="Date"><time datetime="{{ $row['date'] }}">{{ Figures::short($row['date']) }}</time></td>
    <td class="lead"><a class="entry-no" href="{{ ExpenseWords::page($row['kind'], $row['id']) }}">{{ $row['label'] }}</a>@if ($how !== '') <span class="doc-ref">{{ $how }}</span>@endif @if ($row['void_date'] !== null)<div class="chips"><span class="chip off">Void {{ Figures::short($row['void_date']) }}</span></div>@endif</td>
    @if ($names)
        <td data-label="Vendor">@if ($row['vendor'] === null)<span class="muted-cell">No vendor</span>@else<a href="{{ route('expenses.vendors.show', $row['vendor_id']) }}">{{ $row['vendor'] }}</a>@endif</td>
    @endif
    <td data-label="{{ in_array($row['kind'], [Expense::KIND_VENDOR_REFUND, VendorCreditRefund::DOCUMENT_TYPE], true) ? 'Paid into' : 'Paid from' }}">{{ ExpenseWords::account($row['money_account']) }}</td>
    <td data-label="Account">@if ($row['kind'] === BillPayment::DOCUMENT_TYPE)<a href="{{ route('expenses.bills', array_filter(['vendor' => $row['vendor_id']])) }}">{{ $row['account_words'] }}</a>@elseif ($row['account'] === null){{ $row['account_words'] }}@else<span class="code">{{ $row['account']->code }}</span> {{ $row['account']->name }}@endif</td>
    <td data-label="Receipt">@if ($row['receipts'] > 0)<span class="receipt-mark">{{ BooksIcons::svg('clip') }}<span>{{ Figures::count($row['receipts'], 'receipt', 'receipts') }}</span></span>@elseif (ExpenseWords::takesReceipts($row['kind']))<span class="receipt-mark none">No receipt</span>@endif</td>
    <td class="num main-amount" data-label="Amount">{{ Settling::plain($row['amount']->minor()) }}</td>
</tr>
