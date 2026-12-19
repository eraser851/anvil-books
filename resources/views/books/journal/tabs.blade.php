{{-- The journal's two tabs: posted entries and drafts. current: "entries" or "drafts". --}}
<nav class="subnav" aria-label="Journal"><ul class="tabs">
    <li><a href="{{ route('journal') }}" @if ($current === 'entries') aria-current="page" @endif>Entries</a></li>
    @can('post-entries')
        <li><a href="{{ route('journal.drafts') }}" @if ($current === 'drafts') aria-current="page" @endif>Drafts</a></li>
    @endcan
</ul></nav>
