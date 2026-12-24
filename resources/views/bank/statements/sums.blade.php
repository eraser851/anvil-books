{{--
    From the books' balance to the bank's (mockups/books-0.9, "Why the two differ").
      sums  App\Http\Banking\StatementWords::sums()
--}}
<dl class="figure-rows doc-totals wide-rows">
    @foreach ($sums['rows'] as $row)
        <div><dt>{{ $row['term'] }}@if ($row['note'] !== null)<span class="fig-note">{{ $row['note'] }}</span>@endif</dt><dd>{{ $row['amount'] }}</dd></div>
    @endforeach
    <div class="total-fig"><dt>{{ $sums['total']['term'] }}</dt><dd>{{ $sums['total']['amount'] }}</dd></div>
</dl>
