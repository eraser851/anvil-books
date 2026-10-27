@extends('anvil-ui::layouts.split')

@use('Anvil\Core\Product')
@use('Anvil\Platform\Install\Wizard')

@section('title', 'Your '.Product::word('organization'))

@section('content')
    <form method="post" action="{{ route('install.business.store') }}" class="stack-lg" novalidate>
        @csrf

        @include('anvil-platform::install.partials.heading', ['step' => 'business', 'title' => 'Your '.Product::word('organization')])

        @include('anvil-platform::install.partials.errors')

        <div class="stack">
            <x-anvil-ui::field name="name" :label="Product::capitalized('organization').' name'" :value="$values['name']" autocomplete="organization" required
                     :help="Product::word('organization_help') === '' ? null : Product::word('organization_help')" />

            <div class="field">
                <label for="field-address">Address <span class="muted">(optional)</span></label>
                <textarea id="field-address"
                          name="address"
                          rows="3"
                          autocomplete="street-address"
                          aria-describedby="field-address-help @error('address') field-address-error @enderror"
                          @error('address') aria-invalid="true" @enderror>{{ $values['address'] }}</textarea>
                <p class="help" id="field-address-help">You can leave this empty and add it later.</p>
                @error('address')
                    <p class="error" id="field-address-error">{{ $message }}</p>
                @enderror
            </div>
        </div>

        <div class="cluster">
            <a class="button secondary" href="{{ route(Wizard::route(Wizard::previous('business'))) }}">Back</a>
            <button type="submit" class="button primary">Continue</button>
        </div>
    </form>
@endsection
