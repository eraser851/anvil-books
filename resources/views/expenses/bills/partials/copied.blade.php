{{--
    What a copy corrects, above its form, after "Void and copy" (as mockups/books-0.8, BM158).
      copied  App\Http\Bills\BillPages::copied(), or null: then nothing is drawn
      noun    "payment", "credit"
      page    the route of the voided one's page
--}}
@use('App\Http\Books\Figures')
@if ($copied !== null)
    <div class="notice info" role="status"><strong>Copied from <a class="entry-no" href="{{ route($page, $copied['id']) }}">{{ $copied['label'] }}</a>,</strong> which was voided on <time datetime="{{ $copied['void_date'] }}">{{ Figures::words($copied['void_date']) }}</time> by <a class="entry-no" href="{{ route('journal.entry', $copied['entry']) }}">{{ $copied['entry']->number }}</a>. {{ $copied['note'] }}Change what was wrong, then record it: the copy is a new {{ $noun }} with a new number.</div>
@endif
