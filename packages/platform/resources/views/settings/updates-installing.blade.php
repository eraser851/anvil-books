@extends('anvil-ui::layouts.app')

@use('Anvil\Core\Product')

{{--
    Shown once "Install now" has started the launcher's update helper. The app
    stops a moment after this page is sent, so it holds no form and no link
    that would need the app: it says what is happening and what to do next.

    Given by UpdatesController::install():
      from  the version in use now
      to    the version being installed
--}}

@section('title', 'Installing the update')
@section('eyebrow', 'Settings')
@section('heading', 'Installing version '.$to)

@section('content')
    <div class="stack-lg">
        <div class="notice info" role="status">
            <strong>The update has started</strong>
            The app stops now, makes a backup of your {{ Product::word('data') }}, puts version {{ $to }} in place of version {{ $from }}, and starts again. This takes a minute or two, longer on a big install. While it runs, this window does not answer.
        </div>

        <section class="panel" aria-labelledby="next-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Next</p>
                    <h2 id="next-title">When it is done</h2>
                </div>
            </div>

            <div class="stack">
                <p>Wait a minute, then reload this window and open Settings &gt; Updates. It says how the update went. If the new version did not work, version {{ $from }} was put back and your {{ Product::word('data') }} were restored from the backup made just before the update, and the page says so.</p>
                <p class="muted">Keep the computer on and do not start the app again by hand until it answers. If it has not answered after ten minutes, the launcher's log, <code>logs/launcher.log</code> in the data folder, says how far the update got.</p>
            </div>
        </section>
    </div>
@endsection
