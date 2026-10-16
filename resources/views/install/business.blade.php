@extends('layouts.plain')

@section('title', 'Your business')

@section('content')
    <form method="post" action="{{ route('install.business.store') }}" class="stack-lg" novalidate>
        @csrf

        @include('install.partials.heading', ['step' => 'business', 'title' => 'Your business'])

        @include('install.partials.errors')

        <div class="stack">
            <x-field name="name" label="Business name" :value="$values['name']" autocomplete="organization" required
                     help="As you want it to appear on your documents later." />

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
            <a class="button secondary" href="{{ route('install.owner') }}">Back</a>
            <button type="submit" class="button primary">Continue</button>
        </div>
    </form>
@endsection
