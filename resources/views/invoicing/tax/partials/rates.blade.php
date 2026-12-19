{{--
    The sales tax rates, earliest first (mockups/books-0.7, sales-tax and sales-tax-rate).
      rates     rate (SalesTaxRate), starts_on, until (the day before the next starts, or null)
      removing  whether each row offers Remove
--}}
@use('App\Http\Books\Figures')
@use('App\Invoicing\InvoiceArithmetic')
<table class="amount-table rtable rate-list">
    <caption class="visually-hidden">Sales tax rates and when each starts</caption>
    <thead><tr><th scope="col">Name</th><th scope="col" class="num">Rate</th><th scope="col">Starts on</th><th scope="col">In force</th>@if ($removing)<th scope="col"><span class="visually-hidden">Remove</span></th>@endif</tr></thead>
    <tbody>
        @foreach ($rates as $row)
            <tr>
                <td class="lead">{{ $row['rate']->name }}</td>
                <td class="num" data-label="Rate"><span class="rate">{{ InvoiceArithmetic::percent((int) $row['rate']->rate_millionths) }}%</span></td>
                <td data-label="Starts on"><time datetime="{{ $row['starts_on'] }}">{{ Figures::words($row['starts_on']) }}</time></td>
                <td data-label="In force">@if ($row['until'] !== null)Until {{ Figures::words($row['until']) }}@else From its start @endif</td>
                @if ($removing)
                    <td data-label="Remove"><form method="post" action="{{ route('sales.tax.remove', $row['rate']) }}">@csrf<button type="submit" class="button secondary small">Remove<span class="visually-hidden"> the rate from {{ Figures::words($row['starts_on']) }}</span></button></form></td>
                @endif
            </tr>
        @endforeach
    </tbody>
</table>
