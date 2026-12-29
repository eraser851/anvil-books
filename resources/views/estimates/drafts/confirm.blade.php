@extends('anvil-ui::layouts.app')

{{--
    "Issue this estimate?" (EstimateDraftsController@confirm; drawn as an invoice's question is,
    mockups/books-0.7, invoice-issue-confirm, with what books-0.13's NOTES say it holds): what
    issuing does, with the number the estimate takes.
      draft     App\Models\EstimateDraft
      view      App\Estimates\EstimateDraftView: nothing stops it issuing
      number    the number it takes ("EST-0008")
      replaces  App\Models\Estimate it is to replace, or null
--}}

@use('Anvil\Core\Money')
@use('App\Http\Books\Figures')

@section('title', 'Issue this estimate?')
@section('eyebrow', 'Sales')
@section('heading', 'Issue this estimate?')

@section('content')
    <div class="stack-lg">
        <section class="panel" aria-labelledby="ic-what">
            <h2 id="ic-what" class="visually-hidden">What issuing does</h2>
            <dl class="entry-facts">
                <div><dt>For</dt><dd>{{ $view->contact?->name }}</dd></div>
                <div><dt>Estimate date</dt><dd><time datetime="{{ $view->estimateDate }}">{{ Figures::words($view->estimateDate) }}</time></dd></div>
                <div><dt>Good until</dt><dd>@if ($view->goodUntil !== null)<time datetime="{{ $view->goodUntil }}">{{ Figures::words($view->goodUntil) }}</time>@else Not given @endif</dd></div>
                <div><dt>Total</dt><dd>{{ Money::ofMinor($view->figures->totalMinor)->format() }}</dd></div>
            </dl>
            <ul class="defs">
                <li>It takes the number <strong>{{ $number }}</strong>, the next in the estimate sequence.</li>
                @if ($replaces !== null)
                    <li>{{ $replaces->number }} then reads replaced by {{ $number }}, and takes no answer and no invoice any more.</li>
                @endif
                <li>Its PDF is made and stored, and is never made again.</li>
                <li>It puts nothing in the books, and nothing is owed on it.</li>
                <li><strong>After this it can't be edited.</strong> A changed offer is a new estimate.</li>
            </ul>
            <form method="post" action="{{ route('sales.estimates.drafts.issue', $draft) }}" class="cluster form-actions">
                @csrf
                <input type="hidden" name="version" value="{{ $draft->version }}">
                <button type="submit" class="button primary">Issue as {{ $number }}</button>
                <a class="button secondary" href="{{ route('sales.estimates.drafts.edit', $draft) }}">Back to the draft</a>
            </form>
        </section>
    </div>
@endsection
