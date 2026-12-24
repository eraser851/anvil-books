{{-- A line that is several customers' payments is not one payment (the mockups' first answer; mockups/books-0.9, record-payment). --}}
<div class="notice info" role="note">Is this line several customers' payments? Record each payment first, received into Undeposited funds, then <a href="{{ route('bank.record', [$line, 'deposit']) }}">record this line as a deposit</a> that holds them.</div>
