@extends('anvil-ui::layouts.app')

{{--
    Settings > About, for everyone who is signed in.

    Given by AboutController:
      version                 the version of this copy, or null when it does not know it
      prerelease              whether that version is a pre-release
      canUpdate               whether this person may open Settings > Updates
      source                  the address of the source code, or null when the product names none
      sourceIsForThisVersion  whether that address is for exactly this version
      owner                   whether this person is the owner
      dataFolder              the data folder, for the owner only (null otherwise)
      programFolder           the program folder, for the owner only (null otherwise)
      parts                   the main parts and their licenses: [name, license]
      hasNotices              whether this copy has the full notices file
      noticesName             the name of the notices file a release carries
--}}

@section('title', 'About')
@section('eyebrow', 'Settings')
@section('heading', 'About')

@section('content')
    <div class="stack-lg">
        {{-- The product's own part, above this install's facts: the view config('anvil.views.about') names, if any. --}}
        @if (config('anvil.views.about') !== null)
            @include(config('anvil.views.about'))
        @endif

        <section class="panel" aria-labelledby="about-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">This install</p>
                    <h2 id="about-title">{{ config('anvil.name') }}</h2>
                </div>
            </div>

            <dl class="facts">
                <dt>Version</dt>
                <dd>
                    @if ($version !== null)
                        <p>{{ $version }}@if ($prerelease) <span class="muted">(pre-release)</span>@endif</p>
                    @else
                        <p>Not known. <span class="muted">This copy was not made by a release build.</span></p>
                    @endif
                    @if ($canUpdate)
                        <p class="muted small">Updates are installed from <a href="{{ route('updates.show') }}">Settings › Updates</a>. This app never checks for updates by itself.</p>
                    @else
                        <p class="muted small">This app never checks for updates by itself.</p>
                    @endif
                </dd>

                <dt>License</dt>
                <dd>
                    <p>GNU Affero General Public License, version 3 or later.</p>
                    <p class="muted small">You may use, study, share and change this program. It comes with no warranty. <a href="{{ route('about.license') }}">Read the license</a></p>
                </dd>

                <dt>Source code</dt>
                <dd>
                    @if ($source !== null)
                        <p><a href="{{ $source }}" rel="noopener noreferrer" referrerpolicy="no-referrer">{{ $sourceIsForThisVersion ? 'The source code of this version' : 'The source code' }}</a></p>
                        <p class="muted small">The license gives everyone who uses this app the right to its source. The link opens the project's page{{ $sourceIsForThisVersion ? ' for version '.$version : '' }} in your browser; nothing is sent from this app.</p>
                    @else
                        <p>The program folder holds the source code of this version.</p>
                        <p class="muted small">The license gives everyone who uses this app the right to its source. Ask the person who runs this install for a copy.</p>
                    @endif
                </dd>

                @if ($owner)
                    <dt>Data folder</dt>
                    <dd>
                        <p><code>{{ $dataFolder }}</code></p>
                        <p class="muted small">Your {{ config('anvil.words.data') }}, settings, keys and backups. An update never replaces it. Keep it on this computer's own disk, not in a synced or network folder.</p>
                    </dd>

                    <dt>Program folder</dt>
                    <dd>
                        <p><code>{{ $programFolder }}</code></p>
                        <p class="muted small">The app itself. An update replaces it.</p>
                    </dd>
                @endif
            </dl>
        </section>

        <section class="panel" aria-labelledby="notices-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Other people's work</p>
                    <h2 id="notices-title">Third-party notices</h2>
                </div>
            </div>

            <div class="stack">
                <p>{{ config('anvil.name') }} is built with free software and fonts from other projects. Each keeps its own license.</p>

                <div class="table-wrap">
                    <table>
                        <caption class="visually-hidden">The main parts and their licenses</caption>
                        <thead>
                            <tr>
                                <th scope="col">Part</th>
                                <th scope="col">License</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($parts as [$part, $license])
                                <tr>
                                    <td>{{ $part }}</td>
                                    <td>{{ $license }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($hasNotices)
                    <p><a href="{{ route('about.notices') }}">Every part and its full license text</a> <span class="muted">(a text file that comes with the app)</span></p>
                @else
                    <p class="muted">Every part and its full license text are in the file <code>{{ $noticesName }}</code>, which comes with each release.</p>
                @endif
            </div>
        </section>
    </div>
@endsection
