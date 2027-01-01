{{--
    A credit note as a PDF page (the invoicing plan's sections D and H), made
    by App\Invoicing\InvoicePdfs::creditNote() from an issued credit note's
    rows, once, at issue. $doc is the document as InvoicePdfs gives it. It
    shares the invoice's stylesheet, resources/pdf/invoice.css.
--}}
<!DOCTYPE html>
<html lang="en-US">
<head>
<meta charset="utf-8">
<title>{{ $doc['title'] }}</title>
</head>
<body>
<div class="p-foot">
<table class="layout"><tr>
<td>{{ $doc['seller']['name'] }} · {{ $doc['number'] }}</td>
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
<h1>Credit note</h1>
<p>{{ $doc['number'] }}</p>
</td>
</tr></table>

<table class="layout p-grid"><tr>
<td>
<h2>Bill to</h2>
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
<tr><td class="fact">Date</td><td class="value">{{ $doc['issue_date'] }}</td></tr>
<tr><td class="fact">On invoice</td><td class="value">{{ $doc['on_invoice'] }}</td></tr>
<tr><td class="fact">Reason</td><td class="value">{{ $doc['reason'] }}</td></tr>
</table>
</td>
</tr></table>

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
<tr class="p-due"><td>Total credit</td><td class="num">{{ $doc['total'] }}</td></tr>
</table>

@if ($doc['exempt_note'] !== null)
<p class="p-note"><strong>Tax-exempt customer.</strong> {{ $doc['exempt_note'] }}</p>
@endif
<p class="p-note">{{ $doc['applied'] }}</p>
</body>
</html>
