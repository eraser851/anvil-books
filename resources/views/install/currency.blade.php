@extends('anvil-ui::layouts.split')

@use('Anvil\Platform\Install\Wizard')

@section('title', 'Currency')

@section('content')
    <form method="post" action="{{ route('install.currency.store') }}" class="stack-lg" novalidate>
        @csrf

        @include('anvil-platform::install.partials.heading', ['step' => 'currency', 'title' => 'Currency'])

        <p class="muted">Anvil Books keeps the whole ledger in one currency. Which one are your books in?</p>

        @include('anvil-platform::install.partials.errors')

        <div class="field">
            <label for="field-currency">Currency</label>
            <select id="field-currency"
                    name="currency"
                    aria-describedby="field-currency-help @error('currency') field-currency-error @enderror"
                    @error('currency') aria-invalid="true" @enderror>
                @foreach ($choices as $code => $label)
                    <option value="{{ $code }}" @selected($selected === $code)>{{ $label }}</option>
                @endforeach
            </select>
            <p class="help" id="field-currency-help">It can't be changed after setup, and Anvil Books never converts between currencies.</p>
            @error('currency')
                <p class="error" id="field-currency-error">{{ $message }}</p>
            @enderror
        </div>

        <div class="cluster">
            <a class="button secondary" href="{{ route(Wizard::route(Wizard::previous('currency'))) }}">Back</a>
            <button type="submit" class="button primary">Continue</button>
        </div>
    </form>
@endsection
