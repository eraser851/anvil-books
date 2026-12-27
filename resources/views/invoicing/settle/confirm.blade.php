@extends('anvil-ui::layouts.app')

{{--
    The one plain question before something final is recorded: a void, a write-off or its undo,
    a refund, a credit note (as "Issue this invoice?" asks before an invoice is issued,
    mockups/books-0.7, invoice-issue-confirm). It says what will happen and that it is recorded,
    shows what it posts, and sends the form again with the answer.
      title        "Void INV-1048?"
      eyebrow      what it is about ("Invoice INV-1048")
      facts        list of [term, words, date or null]: the facts the change is made with
      points       list of sentences: what it does; the last says that it is recorded
      posts        the lines it posts (invoicing.partials.posts), or null
      postsTitle   the heading over them ("The reversal of J-0117")
      postsNote    a sentence under them, or null
      action       where the answer is sent
      hidden       name => value: the form as typed, sent again
      button       the button that records it ("Void INV-1048")
      back         the words of the button that goes back to the form, with what was typed
      receipts     whether receipts may be chosen with the answer (an expense; optional)
      notice       what to look at before answering: title, words, text and href of its link; or null (optional)
      openBills    notices of bills this may be paying (App\Http\Bills\OpenBillWords; optional): they stop nothing
      problems     App\Http\Books\Problems: why the files chosen were not kept (optional)
      refused      the heading over them (optional: an expense's)
--}}

@use('App\Http\Books\Figures')

@section('title', $title)
@section('eyebrow', $eyebrow)
@section('heading', $title)

@section('content')
    <div class="stack-lg">
        @if (($problems ?? null) !== null)
            @include('books.partials.problems', ['title' => $refused ?? 'The expense wasn\'t recorded.'])
        @endif
        @if (($notice ?? null) !== null)
            <div class="notice warning" role="status"><strong>{{ $notice['title'] }}</strong><p>{{ $notice['words'] }} <a href="{{ $notice['href'] }}">{{ $notice['text'] }}</a></p></div>
        @endif
        @foreach ($openBills ?? [] as $open)
            @include('expenses.bills.partials.open-bills-notice', ['open' => $open])
        @endforeach
        <section class="panel" aria-labelledby="cf-what">
            <h2 id="cf-what" class="visually-hidden">What it does</h2>
            <dl class="entry-facts">
                @foreach ($facts as [$term, $words, $datetime])
                    <div><dt>{{ $term }}</dt><dd>@if ($datetime !== null)<time datetime="{{ $datetime }}">{{ $words }}</time>@else{{ $words }}@endif</dd></div>
                @endforeach
            </dl>
            <ul class="defs">
                @foreach ($points as $point)
                    <li>@if ($loop->last)<strong>{{ $point }}</strong>@else{{ $point }}@endif</li>
                @endforeach
            </ul>
            <form method="post" action="{{ $action }}" @if ($receipts ?? false) enctype="multipart/form-data" @endif class="cluster form-actions" novalidate>
                @csrf
                @foreach ($hidden as $name => $value)
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endforeach
                @if ($receipts ?? false)
                    @include('expenses.partials.receipt-field')
                @endif
                <button type="submit" class="button primary" name="step" value="confirm">{{ $button }}</button>
                <button type="submit" class="button secondary" name="step" value="edit">{{ $back }}</button>
            </form>
        </section>

        @if ($posts !== null)
            <section class="panel" aria-labelledby="cf-posts">
                <div class="panel-heading"><div><p class="eyebrow">What it posts</p><h2 id="cf-posts">{{ $postsTitle }}</h2></div></div>
                @include('invoicing.partials.posts', ['rows' => $posts, 'caption' => 'The lines it posts'])
                @if ($postsNote !== null)
                    <p class="sign-rule">{{ $postsNote }}</p>
                @endif
            </section>
        @endif
    </div>
@endsection
