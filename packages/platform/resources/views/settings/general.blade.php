@extends('anvil-ui::layouts.app')

{{--
    Settings > General: the install's time zone, for the owner only.

    Given by GeneralController:
      zones     the list: heading => [zone name => label]
      timezone  the zone that is chosen (what was picked before a refused save, or what is in use)
      now       the time it is in the zone in use, as text

    The product may add its own part above the time zone: the view config('anvil.views.general')
    names, if any (in Books, the currency and the fiscal year). It is drawn outside this form,
    with its own form if it has one, so the two never post each other's fields.
--}}

@section('title', 'General')
@section('eyebrow', 'Settings')
@section('heading', 'General')

@section('content')
    <div class="stack-lg">
    @if (config('anvil.views.general') !== null)
        @include(config('anvil.views.general'))
    @endif

    <form method="post" action="{{ route('general.update') }}" class="stack-lg" novalidate>
        @csrf

        @if (session('status'))
            <div class="notice success" role="status">
                <strong>{{ session('status') }}</strong>
            </div>
        @endif

        @include('anvil-ui::partials.error-summary', ['title' => 'The time zone needs fixing'])

        <section class="panel" aria-labelledby="time-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">This install</p>
                    <h2 id="time-title">Date and time</h2>
                </div>
                <span class="pill">Owner only</span>
            </div>

            <div class="stack">
                <p>The time zone decides what "today" and "this month" mean: the date a new entry starts with, what is due today, and the times shown. It is one setting for everyone who uses this install.</p>

                <div class="field narrow">
                    <label for="field-timezone">Time zone</label>
                    <select id="field-timezone"
                            name="timezone"
                            aria-describedby="field-timezone-help @error('timezone') field-timezone-error @enderror"
                            @error('timezone') aria-invalid="true" @enderror>
                        @include('anvil-platform::partials.timezone-options', ['zones' => $zones, 'chosen' => $timezone])
                    </select>
                    <p class="help" id="field-timezone-help">Entries already saved keep their dates. Only "today", "this month" and the times shown follow this setting.</p>
                    @error('timezone')
                        <p class="error" id="field-timezone-error">{{ $message }}</p>
                    @enderror
                </div>

                <p class="now-line">There it is now <strong>{{ $now }}</strong>.</p>
            </div>
        </section>

        <div class="cluster">
            <button type="submit" class="button primary">Save</button>
        </div>
    </form>
    </div>
@endsection
