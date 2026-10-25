@extends('anvil-ui::layouts.plain')

{{--
    Shown instead of setup when the site has no application key: APP_KEY is not
    set, and no key could be made in app.key in the data folder. Without a key
    no page that uses a session can work. This page uses none.
--}}

@section('title', 'Setup cannot start')

@section('content')
    <div class="stack">
        <p class="eyebrow">Setup</p>
        <h1>Setup cannot start yet</h1>
        <p>This site needs an application key, which it uses to protect its cookies and sessions. None is set, and the site could not make one in its data folder, so the data folder cannot be written to.</p>
        <p class="muted">Allow this site to write to its data folder, then reload this page. If you manage the environment file yourself, you can set <code>APP_KEY</code> there instead. The shared hosting page in the documentation explains both.</p>
    </div>
@endsection
