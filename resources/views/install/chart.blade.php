@extends('anvil-ui::layouts.split')

@use('Anvil\Platform\Install\Wizard')

@section('title', 'Chart of accounts')

@section('content')
    <form method="post" action="{{ route('install.chart.store') }}" class="stack-lg" novalidate>
        @csrf

        @include('anvil-platform::install.partials.heading', ['step' => 'chart', 'title' => 'Chart of accounts'])

        <p class="muted">The chart of accounts is the list of accounts your books use, such as income, expenses and bank accounts. How do you want to start?</p>

        @include('anvil-platform::install.partials.errors', ['fields' => ['chart' => 'field-chart-'.array_key_first($choices)]])

        <fieldset class="field" @error('chart') aria-describedby="field-chart-error" @enderror>
            <legend class="visually-hidden">How to start your chart of accounts</legend>
            <div class="stack">
                @foreach ($choices as $key => $choice)
                    <label class="choice">
                        <input type="radio" name="chart" id="field-chart-{{ $key }}" value="{{ $key }}" @checked($selected === $key)>
                        <span class="stack-sm">
                            <strong>{{ $choice['label'] }}</strong>
                            <span class="muted">{{ $choice['help'] }}</span>
                        </span>
                    </label>
                @endforeach
            </div>
            @error('chart')
                <p class="error" id="field-chart-error">{{ $message }}</p>
            @enderror
        </fieldset>

        <div class="notice info">
            <strong>Created in a later version</strong>
            The chart of accounts will be created in a later version. For now, only your choice is saved.
        </div>

        <div class="cluster">
            <a class="button secondary" href="{{ route(Wizard::route(Wizard::previous('chart'))) }}">Back</a>
            <button type="submit" class="button primary">Continue</button>
        </div>
    </form>
@endsection
