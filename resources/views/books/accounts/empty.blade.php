@extends('anvil-ui::layouts.app')

{{-- The chart before it has an account (mockups/books-0.6, accounts-empty). --}}

@use('Anvil\Ui\Icon')

@section('title', 'Accounts')
@section('heading', 'Accounts')

@section('content')
    @include('books.accounts.tabs', ['current' => 'chart'])
    @if (session('status'))
        <div class="notice danger" role="alert"><strong>{{ session('status') }}</strong></div>
    @endif
    <section class="panel empty-state" aria-label="No accounts yet">
        {{ Icon::svg('accounts') }}
        <p><strong>No accounts yet</strong></p>
        <p>Nothing can be posted without accounts. Start from the standard chart for a small service business and change it as you go, or import your own from a CSV file.</p>
        @can('manage-chart')
            <form method="post" action="{{ route('accounts.standard') }}" class="cluster">
                @csrf
                <button type="submit" class="button primary">Use the standard chart</button><a class="button secondary" href="{{ route('accounts.import') }}">Import a chart</a>
            </form>
        @endcan
    </section>
@endsection
