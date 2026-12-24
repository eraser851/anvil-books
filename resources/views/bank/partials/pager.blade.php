{{--
    From one page of a list to the next.
      first, last    the places of the first and the last shown
      count          how many there are
      page, pages    this page, and how many there are
      what           "Lines", "Imports"
      address        Closure(int $page): string
--}}
@if ($pages > 1)
    <nav class="pager" aria-label="Pages of {{ strtolower($what) }}">
        <p>{{ $what }} {{ $first }} to {{ $last }} of {{ number_format($count) }}.</p>
        <div class="cluster">
            @if ($page > 1)
                <a class="button secondary small" href="{{ $address($page - 1) }}">Page {{ $page - 1 }}</a>
            @endif
            @if ($page < $pages)
                <a class="button secondary small" href="{{ $address($page + 1) }}">Page {{ $page + 1 }}</a>
            @endif
        </div>
    </nav>
@endif
