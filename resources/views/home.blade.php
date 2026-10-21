@extends('layouts.app')

@section('title', 'Home')
@section('eyebrow', 'Home')
@section('heading', $business['name'] ?? config('anvil.name'))

@section('content')
    <section class="panel stack">
        <p>You are signed in as {{ auth()->user()->name }}.</p>
        <div class="notice warning" role="status">
            <strong>Pre-release</strong>
            Setup and signing in work. Clients, invoices, payments and the rest of the bookkeeping arrive in later versions.
        </div>
        <p class="muted">The look of the application can already be changed: pick a theme, light or dark mode, and fonts, and set your business name, logo and accent color.</p>
        <div class="cluster">
            <a class="button primary" href="{{ route('appearance.edit') }}">Appearance settings</a>
            <a class="button secondary" href="{{ route('branding.edit') }}">Branding settings</a>
            @if (config('anvil.design_page'))
                <a class="button secondary" href="{{ route('design') }}">See every component</a>
            @endif
        </div>
    </section>
@endsection
