@extends('layouts.app')

@section('eyebrow', 'Pre-release')
@section('heading', config('anvil.name'))

@section('content')
    <section class="panel stack">
        <p>Pre-release scaffold. Nothing here is installable yet.</p>
        <p class="muted">The look of the application can already be changed: pick a theme, light or dark mode, and fonts.</p>
        <div class="cluster">
            <a class="button primary" href="{{ route('appearance.edit') }}">Appearance settings</a>
            @if (config('anvil.design_page'))
                <a class="button secondary" href="{{ route('design') }}">See every component</a>
            @endif
        </div>
    </section>
@endsection
