@extends('anvil-ui::layouts.app')

{{--
    The one plain question before a date is skipped or a schedule retired (mockups/books-0.12: skip,
    phone-skip, schedule-retire). Nothing posts, so nothing is shown that would.
      eyebrow   what it is about
      title     the question
      facts     list of [term, words, date or null, href or null]
      points    list of sentences; the last says what is final
      action    where the answer is sent
      hidden    name => value
      reason    the reason as typed, or null when none is asked for
      button    the button that does it
      back      [words, href]
      problems  App\Http\Books\Problems
      refused   the heading over them
--}}

@section('title', $title)
@section('eyebrow', $eyebrow)
@section('heading', $title)

@section('content')
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => $refused])
        <section class="panel" aria-labelledby="cf-what">
            <h2 id="cf-what" class="visually-hidden">What it does</h2>
            <dl class="entry-facts">
                @foreach ($facts as [$term, $words, $datetime, $href])
                    <div><dt>{{ $term }}</dt><dd>@if ($href !== null)<a class="entry-no" href="{{ $href }}">{{ $words }}</a>@elseif ($datetime !== null)<time datetime="{{ $datetime }}">{{ $words }}</time>@else{{ $words }}@endif</dd></div>
                @endforeach
            </dl>
            <ul class="defs">
                @foreach ($points as $point)
                    <li>@if ($loop->last)<strong>{{ $point }}</strong>@else{{ $point }}@endif</li>
                @endforeach
            </ul>
            <form method="post" action="{{ $action }}" @if ($reason !== null) class="after-text" @endif aria-label="{{ $title }}" novalidate>
                @csrf
                @foreach ($hidden as $name => $value)
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endforeach
                @if ($reason !== null)
                    <div class="field"><label for="sk-reason">Reason</label><textarea id="sk-reason" name="reason" rows="2" maxlength="{{ App\Recurring\DueDates::REASON_LIMIT }}" {!! $problems->attributesWithHelp('sk-reason') !!}>{{ $reason }}</textarea><p class="help" id="sk-reason-help">Optional. It is shown beside the date on the schedule's page.</p>@include('books.partials.field-error', ['id' => 'sk-reason'])</div>
                @endif
                <div class="cluster form-actions"><button type="submit" class="button primary">{{ $button }}</button><a class="button secondary" href="{{ $back[1] }}">{{ $back[0] }}</a></div>
            </form>
        </section>
    </div>
@endsection
