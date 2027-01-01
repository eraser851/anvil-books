{{--
    What one record tells, in a list and in a table of what changed.
      told     App\History\Told
      caption  the table's caption
--}}
@use('App\History\Telling')

@if ($told->facts() !== [])
    <dl class="entry-facts history-facts">
        @foreach ($told->facts() as $row)
            <div><dt>{{ $row->label }}</dt><dd>@if ($row->url !== null)<a href="{{ $row->url }}">{{ $row->text }}</a>@else{{ $row->text }}@endif</dd></div>
        @endforeach
    </dl>
@endif
@if ($told->changes() !== [])
    <table class="amount-table rtable history-changes">
        <caption class="visually-hidden">{{ $caption }}</caption>
        <thead><tr><th scope="col">What changed</th><th scope="col">Before</th><th scope="col">After</th></tr></thead>
        <tbody>
            @foreach ($told->changes() as $row)
                <tr><td class="lead">{{ $row->label }}</td><td data-label="Before">{{ $row->before }}</td><td data-label="After">{{ $row->text }}</td></tr>
            @endforeach
        </tbody>
    </table>
@endif
@if ($told->isUnchanged())
    <p>It was saved, and nothing in it was different.</p>
@endif
@if ($told->untold)
    <p>{{ Telling::UNTOLD }}</p>
@endif
