@extends('anvil-ui::layouts.app')

{{--
    The drafts (DraftsController@index; mockups/books-0.6, drafts).
      rows      draft, lines (count), debits (Money), balanced
      blocking  the ended, unclosed fiscal year a draft is dated in: year, count; or null
--}}

@use('App\Http\Books\Figures')

@section('title', 'Drafts')
@section('heading', 'Journal')
@section('actions')
    <a class="button primary" href="{{ route('journal.create') }}">New journal entry</a>
@endsection

@section('content')
    <p class="page-lead">Drafts are entries still being written. They have no number and are not in the books until posted.</p>
    @include('books.journal.tabs', ['current' => 'drafts'])
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status"><strong>{{ session('status') }}</strong></div>
        @endif

        @if ($blocking !== null)
            <div class="notice warning" role="status"><strong>{{ $blocking['count'] === 1 ? 'One draft is' : Figures::count($blocking['count'], 'draft', 'drafts').' are' }} dated in {{ $blocking['year'] }}.</strong> {{ $blocking['year'] }} can't be closed until {{ $blocking['count'] === 1 ? 'it is' : 'they are' }} posted or discarded.</div>
        @endif

        @if ($rows === [])
            <section class="panel empty-state" aria-label="No drafts">
                <p><strong>No drafts</strong></p>
                <p>A journal entry you save without posting waits here until you post or discard it.</p>
                <div class="cluster"><a class="button primary" href="{{ route('journal.create') }}">New journal entry</a></div>
            </section>
        @else
            <section class="panel" aria-labelledby="d-list">
                <div class="panel-heading"><div><h2 id="d-list">{{ Figures::count(count($rows), 'draft', 'drafts') }}</h2></div></div>
                <table class="amount-table rtable">
                    <caption class="visually-hidden">Drafts</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col">Memo</th><th scope="col">Lines</th><th scope="col" class="num">Debits</th><th scope="col">State</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td data-label="Date">@if ($row['draft']->entry_date !== null)<time datetime="{{ $row['draft']->entry_date }}">{{ Figures::short($row['draft']->entry_date) }}</time>@else No date yet @endif</td>
                                <td class="full" data-label="Memo"><a href="{{ route('journal.edit', $row['draft']) }}">{{ $row['draft']->memo ?: 'Draft with no memo' }}</a></td>
                                <td data-label="Lines">{{ $row['lines'] }}</td>
                                <td class="num" data-label="Debits">{{ $row['debits']->plain() }}</td>
                                <td data-label="State">@if ($row['balanced'])<span class="chip ok">Balanced</span>@else<span class="chip off">Not balanced yet</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endif
    </div>
@endsection
