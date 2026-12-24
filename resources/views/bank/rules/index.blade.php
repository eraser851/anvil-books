@extends('anvil-ui::layouts.app')

{{--
    The bank rules, in the order they are read (RulesController@index and @reorder; mockups/books-0.9: rules, rules-none).
    The two buttons of a rule send the order wanted beside the order seen, so a list that changed since is refused.
      rules     App\Models\BankRule in use, in order
      chart, contacts  by id
      problems  App\Http\Books\Problems
--}}

@use('App\Http\Banking\BankPages')
@use('App\Http\Banking\RuleWords')

@section('title', 'Rules')
@section('heading', 'Bank')
@section('actions')
    @can('reconcile-bank')<a class="button primary" href="{{ route('bank.rules.create') }}">New rule</a>@endcan
@endsection

@section('content')
    <p class="page-lead">Read from the top: the first rule that fits a line is the one that suggests.</p>
    @include('bank.partials.tabs', ['current' => 'bank.rules'])
    <div class="stack-lg bank">
        @include('bank.partials.news')
        @include('books.partials.problems', ['title' => 'The order wasn\'t changed.'])
        @if ($rules->isEmpty())
            <section class="panel" aria-labelledby="rl-h">
                <div class="panel-heading"><div><h2 id="rl-h">There are no rules</h2></div></div>
                <p>A rule suggests what a line of the bank is when nothing in the books agrees with it: an expense, a vendor's refund or a transfer. After you record a line by hand, "Remember this" offers a rule already filled in.</p>
            </section>
        @else
            <section class="panel" aria-labelledby="rl-h">
                <div class="panel-heading"><div><h2 id="rl-h">Rules, in order</h2></div></div>
                @can('reconcile-bank')
                    <form method="post" action="{{ route('bank.rules.reorder') }}" id="rl-order" aria-label="The order of the rules">
                        @csrf
                        @foreach ($rules as $rule)<input type="hidden" name="seen[]" value="{{ $rule->id }}">@endforeach
                    </form>
                @endcan
                    <table class="amount-table rtable">
                        <caption class="visually-hidden">Rules, in the order they are read</caption>
                        <thead><tr><th scope="col">When the bank writes</th><th scope="col">On</th><th scope="col">Suggest</th>@can('reconcile-bank')<th scope="col">Order</th><th scope="col"><span class="visually-hidden">Edit</span></th>@endcan</tr></thead>
                        <tbody>
                            @foreach ($rules as $rule)
                                @php
                                    $n = $loop->iteration;
                                    $what = RuleWords::suggests($rule, $chart, $contacts);
                                    $text = BankPages::shown($rule->text);
                                @endphp
                                <tr><td class="lead">{{ $n }}. {{ $text }}<span class="m-sub">{{ RuleWords::when($rule) }}</span></td><td class="full" data-label="On">{{ RuleWords::on($rule, $chart) }}</td><td class="full" data-label="Suggest">{{ $what['name'] }}<span class="m-sub">{{ $what['words'] }}</span></td>@can('reconcile-bank')<td class="full" data-label="Order"><span class="rule-order">@if (! $loop->first)<button type="submit" form="rl-order" class="button secondary small" name="up" value="{{ $loop->index }}">Up<span class="visually-hidden">, rule {{ $n }}</span></button>@endif @if (! $loop->last)<button type="submit" form="rl-order" class="button secondary small" name="down" value="{{ $loop->index }}">Down<span class="visually-hidden">, rule {{ $n }}</span></button>@endif @if ($loop->count === 1)Only one @endif</span></td><td><a href="{{ route('bank.rules.edit', $rule) }}">Edit<span class="visually-hidden"> rule {{ $n }}, {{ $text }}</span></a></td>@endcan</tr>
                            @endforeach
                        </tbody>
                    </table>
                <p class="sign-rule">A line that agrees with something in the books is offered as a match first; rules speak only for the rest. Changing a rule changes nothing recorded.</p>
            </section>
        @endif
    </div>
@endsection
