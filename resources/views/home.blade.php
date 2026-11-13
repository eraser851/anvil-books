@extends('anvil-ui::layouts.app')

@section('title', 'Home')
@section('eyebrow', 'Home')
@section('heading', $business['name'] ?? config('anvil.name'))

@section('content')
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status">
                <strong>{{ session('status') }}</strong>
            </div>
        @endif

        @error('backup')
            <div class="notice danger" role="alert">
                <strong>That did not work</strong>
                {{ $message }}
            </div>
        @enderror

        {{-- Only the owner is reminded, and only while backups need something (see HomeController). --}}
        @include('anvil-platform::partials.backup-reminder', ['reminder' => $backupReminder])

        <section class="panel stack">
            @include('anvil-ui::partials.illustration', ['name' => 'home'])
            <p>You are signed in as {{ auth()->user()->name }}.</p>
            <div class="notice warning" role="status">
                <strong>Pre-release</strong>
                Setup and signing in work. Clients, invoices, payments and the rest of the bookkeeping arrive in later versions.
            </div>
            <p class="muted">The look of the application can already be changed: pick a theme, light or dark mode, and fonts, and set your business name, logo and accent color.</p>
            <div class="cluster">
                <a class="button primary" href="{{ route('appearance.edit') }}">Appearance settings</a>
                @can('manage-branding')
                    <a class="button secondary" href="{{ route('branding.edit') }}">Branding settings</a>
                @endcan
                @if (config('anvil.design_page'))
                    <a class="button secondary" href="{{ route('design') }}">See every component</a>
                @endif
            </div>
        </section>
    </div>
@endsection
