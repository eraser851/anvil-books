{{--
    A payment's receipt as a PDF (the invoicing plan's sections H and I; the
    approved pdf-receipt sheet), made by App\Invoicing\InvoicePdfs::receipt()
    each time it is asked for and never stored. $doc is the receipt as
    InvoicePdfs gives it, every figure already written as text. A void
    payment's receipt says so above everything else. It shares the invoice's
    stylesheet, resources/pdf/invoice.css.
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
<td>{{ $doc['seller']['name'] }} · Made on {{ $doc['made_on'] }}</td>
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
</td>
<td class="p-title">
<h1>Receipt</h1>
<p>{{ $doc['label'] }}</p>
</td>
</tr></table>

@if ($doc['void'] !== null)
<p class="p-void">{{ $doc['void'] }}</p>
@endif

<table class="layout p-grid"><tr>
<td>
<h2>Received from</h2>
<p><strong>{{ $doc['from']['name'] }}</strong></p>
@if ($doc['from']['address'] !== null)
<p class="p-address">{{ $doc['from']['address'] }}</p>
@endif
</td>
<td>
<h2>Details</h2>
<table class="p-facts">
<tr><td class="fact">Date received</td><td class="value">{{ $doc['date'] }}</td></tr>
<tr><td class="fact">Method</td><td class="value">{{ $doc['method'] }}</td></tr>
<tr><td class="fact">Amount</td><td class="value">{{ $doc['amount'] }}</td></tr>
</table>
</td>
</tr></table>

@if ($doc['applied'] !== [])
<h2 class="p-section">Applied to</h2>
<table class="p-lines">
<thead><tr><th>Invoice</th><th class="num">Amount</th></tr></thead>
<tbody>
@foreach ($doc['applied'] as $row)
<tr><td>{{ $row['invoice'] }}</td><td class="num">{{ $row['amount'] }}</td></tr>
@endforeach
</tbody>
</table>
@endif

<table class="p-totals">
@if ($doc['kept_as_credit'] !== null && $doc['void'] === null)
<tr><td>Kept as credit</td><td class="num">{{ $doc['kept_as_credit'] }}</td></tr>
@endif
<tr class="p-due"><td>Received</td><td class="num">{{ $doc['amount'] }}</td></tr>
</table>

@if ($doc['void'] === null)
<p class="p-note">Thank you for your payment.</p>
@endif
</body>
</html>
