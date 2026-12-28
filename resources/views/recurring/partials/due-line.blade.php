{{--
    Over the list of invoices, bills or expenses: the recurring ones that are due, with the way to
    them (mockups/books-0.12, bills-with-link). Nothing while none of the kind is.
      kind  the kind of schedule: bill, expense or invoice
--}}
@use('App\Support\BooksIcons')
@use('App\Http\Books\Figures')
@php
    $due = array_values(array_filter(app(App\Recurring\DueList::class)->on(Anvil\Core\Clock::date()), static fn (App\Recurring\DueLine $line): bool => $line->schedule->kind === $kind));
    $shown = array_slice($due, 0, 3);
    $more = count($due) - count($shown);
@endphp
@if ($due !== [])
    <p class="lock-line">{{ BooksIcons::svg('recurring') }}<span>{{ Figures::count(count($due), "recurring {$kind} is", "recurring {$kind}s are") }} due: @foreach ($shown as $line)<strong>{{ $line->schedule->name }}</strong>, <time datetime="{{ $line->dueDate }}">{{ Figures::words($line->dueDate) }}</time>{{ $loop->last ? ($more === 0 ? '.' : "; and {$more} more.") : ';' }} @endforeach<a href="{{ route('recurring') }}">See what is due</a></span></p>
@endif
