@extends('anvil-ui::layouts.split')

@use('Anvil\Platform\Install\Wizard')

@section('title', 'Fiscal year')

@section('content')
    <form method="post" action="{{ route('install.fiscal-year.store') }}" class="stack-lg" novalidate>
        @csrf

        @include('anvil-platform::install.partials.heading', ['step' => 'fiscal-year', 'title' => 'Fiscal year'])

        <p class="muted">Your <strong>fiscal year</strong> is the twelve months your books count as one year: for the income statement, and for closing the year. Most small businesses use the calendar year.</p>

        @include('anvil-platform::install.partials.errors', ['fields' => ['fiscal_year_start_month' => 'field-fy']])

        <div class="field">
            <label for="field-fy">The fiscal year starts on the first day of</label>
            <select id="field-fy"
                    name="fiscal_year_start_month"
                    aria-describedby="field-fy-help @error('fiscal_year_start_month') field-fy-error @enderror"
                    @error('fiscal_year_start_month') aria-invalid="true" @enderror>
                @foreach ($months as $number => $month)
                    <option value="{{ $number }}" @selected($selected === $number)>{{ $month }}</option>
                @endforeach
            </select>
            <p class="help" id="field-fy-help">January means January 1 to December 31. It can be changed until the first entry is posted.</p>
            @error('fiscal_year_start_month')
                <p class="error" id="field-fy-error">{{ $message }}</p>
            @enderror
        </div>

        <div class="cluster">
            <a class="button secondary" href="{{ route(Wizard::route(Wizard::previous('fiscal-year'))) }}">Back</a>
            <button type="submit" class="button primary">Continue</button>
        </div>
    </form>
@endsection
