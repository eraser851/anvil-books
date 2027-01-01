{{--
    An estimate as a PDF page (section P of the plan for 0.13, drawn to the
    pdf-estimate mockup), made by App\Invoicing\InvoicePdfs from an issued
    estimate's rows, once, at issue, or from a draft for its preview. $doc is
    the document as InvoicePdfs gives it. It shares the invoice's stylesheet,
    resources/pdf/invoice.css. An estimate asks for nothing yet, so no amount
    due and no due date is on it. A preview carries "Draft, not issued" in a
    band and across every page, and no number.
--}}
<!DOCTYPE html>
<html lang="en-US">
<head>
<meta charset="utf-8">
<title>{{ $doc['title'] }}</title>
</head>
<body>
@if ($doc['draft'])
<p class="draft-band">Draft, not issued. A preview made on request and not stored: it has no number until it is issued.</p>
<div class="draft-mark">Draft, not issued</div>
@endif
<div class="p-foot">
<table class="layout"><tr>
<td>{{ $doc['seller']['name'] }} · {{ $doc['number'] ?? 'Draft' }}</td>
<td class="p-page"><span></span></td>
</tr></table>
</div>

<table class="layout p-head"><tr>
<td>
@if ($doc['logo'] !== null)
<img class="p-logo" src="{{ $doc['logo'] }}" alt="{{ $doc['seller']['name'] }}">
@endif
<p class="p-seller-name">{{ $doc['seller']['name'] }}</p>
@if ($doc['seller']['address'] !== null)
<p class="p-address">{{ $doc['seller']['address'] }}</p>
@endif
@include('invoicing.pdf.seller-contact', ['seller' => $doc['seller']])
</td>
<td class="p-title">
<h1>Estimate</h1>
<p>{{ $doc['number'] ?? 'Draft' }}</p>
</td>
</tr></table>

<table class="layout p-grid"><tr>
<td>
<h2>For</h2>
<p><strong>{{ $doc['bill_to']['name'] ?? '' }}</strong></p>
@if ($doc['bill_to']['address'] !== null)
<p class="p-address">{{ $doc['bill_to']['address'] }}</p>
@endif
@if ($doc['bill_to']['email'] !== null)
<p>{{ $doc['bill_to']['email'] }}</p>
@endif
</td>
<td>
<h2>Details</h2>
<table class="p-facts">
<tr><td class="fact">Date</td><td class="value">{{ $doc['issue_date'] ?? '' }}</td></tr>
@if ($doc['good_until'] !== null)
<tr><td class="fact">Good until</td><td class="value">{{ $doc['good_until'] }}</td></tr>
@endif
</table>
</td>
</tr></table>

@if ($doc['introduction'] !== null)
<p class="p-intro">{{ $doc['introduction'] }}</p>
@endif

<table class="p-lines">
<thead><tr><th>Description</th><th class="num">Quantity</th><th class="num">Unit price</th><th class="num">Amount</th></tr></thead>
<tbody>
@foreach ($doc['lines'] as $line)
<tr>
<td>{{ $line['description'] }}@if ($line['taxable']) <span class="p-small">(taxable)</span>@endif</td>
<td class="num">{{ $line['quantity'] }}</td>
<td class="num">{{ $line['unit_price'] }}</td>
<td class="num">{{ $line['amount'] }}</td>
</tr>
@endforeach
</tbody>
</table>

<table class="p-totals">
<tr><td>Subtotal</td><td class="num">{{ $doc['subtotal'] }}</td></tr>
@if ($doc['tax'] !== null)
<tr><td>{{ $doc['tax']['label'] }}</td><td class="num">{{ $doc['tax']['amount'] }}</td></tr>
@endif
<tr class="p-due"><td>Total</td><td class="num">{{ $doc['total'] }}</td></tr>
@if ($doc['tax_sentence'] !== null)
<tr><td class="p-small" colspan="2">{{ $doc['tax_sentence'] }}</td></tr>
@endif
</table>

@if ($doc['exempt_note'] !== null)
<p class="p-note"><strong>Tax-exempt customer.</strong> {{ $doc['exempt_note'] }}</p>
@endif
@if ($doc['notes'] !== null)
<div class="p-note"><h2 class="p-sub">Notes</h2><p>{{ $doc['notes'] }}</p></div>
@endif
@if ($doc['terms'] !== null)
<div class="p-note"><h2 class="p-sub">Terms</h2><p>{{ $doc['terms'] }}</p></div>
@endif
</body>
</html>
