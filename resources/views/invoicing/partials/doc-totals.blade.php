{{--
    A document's totals at the right (mockups/books-0.7, doc-totals): the subtotal, the sales
    tax (at its rate, on what was taxable; none, and why; or not worked out when no rate is in
    force), the total, and an issued invoice's open balance.
      subtotal     in cents
      taxBase      the taxable lines added up, in cents (what the tax is worked out on)
      tax          in cents
      total        in cents
      rate         the rate in millionths, or null
      exempt       whether the customer is tax-exempt
      exemptSales  the exempt sales, in cents
      customer     the customer's name, for "Sales tax: none, ... is tax-exempt"
      rateMissing  a line is taxable and no rate is in force on the date (a draft only)
      open         ['date' => 'YYYY-MM-DD', 'minor' => cents] or null
      live         whether the figures change on the page (a draft: aria-live)
--}}
@use('Anvil\Core\Money')
@use('App\Http\Books\Figures')
@use('App\Invoicing\InvoiceArithmetic')
<dl class="figure-rows doc-totals" @if ($live ?? false) aria-live="polite" @endif>
    <div><dt>Subtotal</dt><dd>{{ ($subtotal < 0 ? Money::MINUS : '').Money::ofMinor($subtotal)->plain() }}</dd></div>
    @if ($rateMissing ?? false)
        <div class="note-fig"><dt>Sales tax: no rate in force on this date</dt><dd>Not worked out</dd></div>
    @else
        @if ($exempt && $exemptSales !== 0)
            <div class="note-fig"><dt>Exempt sales (taxable lines, a tax-exempt customer)</dt><dd>{{ Money::ofMinor($exemptSales)->plain() }}</dd></div>
            <div class="note-fig"><dt>Sales tax: none, {{ $customer }} is tax-exempt</dt><dd>0.00</dd></div>
        @elseif ($rate !== null && $taxBase !== 0)
            <div><dt>Sales tax <span class="rate">{{ InvoiceArithmetic::percent($rate) }}%</span> on {{ Money::ofMinor($taxBase)->format() }}</dt><dd>{{ Money::ofMinor($tax)->plain() }}</dd></div>
        @else
            <div class="note-fig"><dt>Sales tax: none, no line is taxable</dt><dd>0.00</dd></div>
        @endif
        <div class="total-fig"><dt>Total</dt><dd>{{ ($total < 0 ? Money::MINUS : '').Money::ofMinor($total)->plain() }}</dd></div>
    @endif
    @if (($open ?? null) !== null)
        <div class="total-fig"><dt>Open balance on <time datetime="{{ $open['date'] }}">{{ Figures::words($open['date']) }}</time></dt><dd>{{ Money::ofMinor($open['minor'])->plain() }}</dd></div>
    @endif
</dl>
