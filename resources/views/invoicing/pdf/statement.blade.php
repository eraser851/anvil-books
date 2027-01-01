{{--
    A customer's statement as a PDF (the invoicing plan's sections H and I;
    the approved pdf-statement sheet), made by
    App\Invoicing\InvoicePdfs::statement() each time it is asked for and
    never stored. $doc is the statement as InvoicePdfs gives it, every figure
    already written as text. It shares the invoice's stylesheet,
    resources/pdf/invoice.css, which repeats the table's heading on each page
    and keeps each line whole.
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
@include('invoicing.pdf.seller-contact', ['seller' => $doc['seller']])
</td>
<td class="p-title">
<h1>Statement</h1>
<p>{{ $doc['from'] }} to {{ $doc['to'] }}</p>
</td>
</tr></table>

<table class="layout p-grid"><tr>
<td>
<h2>Bill to</h2>
<p><strong>{{ $doc['bill_to']['name'] }}</strong></p>
@if ($doc['bill_to']['address'] !== null)
<p class="p-address">{{ $doc['bill_to']['address'] }}</p>
@endif
</td>
<td>
<h2>Balance</h2>
<table class="p-facts">
@foreach ($doc['balances'] as $balance)
<tr><td class="fact">On {{ $balance['on'] }}</td><td class="value num">{{ $balance['amount'] }}</td></tr>
@endforeach
</table>
</td>
</tr></table>

<table class="p-lines">
<thead><tr><th>Date</th><th>Document</th><th class="num">Charges</th><th class="num">Credits</th><th class="num">Balance</th></tr></thead>
<tbody>
@foreach ($doc['rows'] as $row)
<tr>
<td class="nowrap">{{ $row['date'] }}</td>
<td>{{ $row['document'] }}</td>
<td class="num">{{ $row['charges'] }}</td>
<td class="num">{{ $row['credits'] }}</td>
<td class="num">{{ $row['balance'] }}</td>
</tr>
@endforeach
</tbody>
</table>

<table class="p-totals">
<tr class="p-due"><td>Amount due</td><td class="num">{{ $doc['amount_due'] }}</td></tr>
@if ($doc['credit_held'] !== null)
<tr><td>Credit held for you</td><td class="num">{{ $doc['credit_held'] }}</td></tr>
@endif
</table>

@if ($doc['open'] !== [])
<h2 class="p-section">{{ $doc['open_heading'] }}</h2>
<table class="p-lines">
<thead><tr><th>Invoice</th><th>Due</th><th class="num">Days past due</th><th class="num">Open</th></tr></thead>
<tbody>
@foreach ($doc['open'] as $invoice)
<tr>
<td>{{ $invoice['invoice'] }}</td>
<td class="nowrap">{{ $invoice['due'] }}</td>
<td class="num">{{ $invoice['days'] }}</td>
<td class="num">{{ $invoice['open'] }}</td>
</tr>
@endforeach
</tbody>
</table>
@endif

@if ($doc['note'] !== null)
<p class="p-note">{{ $doc['note'] }}</p>
@endif
<p class="p-note">A balance in brackets is credit held for you.</p>
</body>
</html>
