@extends('anvil-ui::layouts.app')

{{--
    Settings > Appearance.

    Just for you (kept in this browser): light or dark, the theme cards (Follow
    Omarchy where it is offered, the twelve, High contrast, Terminal, Hearth, Custom),
    the Custom theme's colors, a Preview of the chosen theme in both modes with its
    accent ramp, and fonts. Then the look for everyone: the owner's own form, or one
    line about what is set for everyone.

    Given by AppearanceController:
      appearance      the look of this page
      values          the form's values (old input first)
      cards           the theme cards, in order
      presets         what "Start from" copies, by theme
      preview         the Custom theme derived from the values, or null
      omarchy         the Omarchy theme read (OmarchyLook), or null
      omarchyOffered  whether Follow Omarchy is offered here
      everyone        the look for everyone (EveryoneLook)
      owner           whether this person may set the look for everyone
      everyoneValues  that form's values
      everyoneChoices that form's theme list

    For the page script (appearance.js): the form is marked data-keep-choices when it
    comes back with errors (it then keeps what was chosen instead of reading the page's
    own theme), and the Custom card names the theme the page goes to when Custom is
    chosen after a one-mode theme (data-page-palette, data-page-href).
--}}

@use('Anvil\Ui\Fonts')
@use('Anvil\Ui\Palettes')
@use('Anvil\Ui\Ramp')
@use('Anvil\Ui\ThemeDeriver')
@use('Anvil\Ui\Http\Controllers\AppearanceController')

@php
    $modeLabels = ['light' => 'Light', 'dark' => 'Dark', 'system' => 'Follow the device'];
    $name = config('anvil.name');

    // The mode a theme fixes, if it has one mode only.
    $lockedModeOf = static function (string $key) use ($omarchy): ?string {
        if (Palettes::isDarkOnly($key)) {
            return 'dark';
        }

        return $key === Palettes::OMARCHY && $omarchy !== null ? $omarchy->mode() : null;
    };

    // What the mode control says when a theme fixes the mode. "{own}" is the person's own choice.
    $lockNoteOf = static function (string $key) use ($omarchy): ?string {
        if (Palettes::isDarkOnly($key)) {
            return Palettes::label($key).' is dark only. Your own choice, {own}, comes back when you choose another theme.';
        }

        if ($key === Palettes::OMARCHY && $omarchy !== null) {
            return 'Your Omarchy theme decides light or dark: "'.$omarchy->name.'" is '.$omarchy->mode().'. Your own choice, {own}, comes back when you stop following Omarchy.';
        }

        return null;
    };

    $chosen = $values['palette'];
    $locked = $lockedModeOf($chosen);
    $lockNote = $lockNoteOf($chosen);
    $ownMode = in_array($values['theme'], array_keys($modeLabels), true) ? $values['theme'] : 'system';
    $previewKey = $chosen === Palettes::OMARCHY && $omarchy === null ? $everyone->palette : $chosen;

    $descriptionOf = static function (string $key) use ($omarchy): string {
        if ($key === Palettes::OMARCHY) {
            return $omarchy !== null
                ? 'Your desktop\'s Omarchy theme, now "'.$omarchy->name.'", made readable. It changes when your Omarchy theme does.'
                : Palettes::description($key);
        }

        return Palettes::description($key);
    };

    // Custom is drawn on the page only once it is saved. Chosen after a one-mode theme, the
    // page goes to this theme instead, so light or dark can be chosen again: the person's
    // saved Custom colors, or else the look for everyone when it has both modes, or else
    // the product's own default.
    if ($appearance->hasSavedCustom()) {
        $unlockedPalette = Palettes::CUSTOM;
        $unlockedHref = route('appearance.custom', ['v' => $appearance->customHash()]);
    } else {
        $unlockedPalette = in_array($everyone->palette, Palettes::shipped(), true) && ! Palettes::isDarkOnly($everyone->palette) ? $everyone->palette : Palettes::default();
        $unlockedHref = null;
    }

    $firstCard = $cards[0] ?? 'harbor';
    $summaryFields = [
        'theme' => 'theme-light',
        'palette' => 'palette-'.$firstCard,
        'accent' => 'accent',
        'sidebar' => 'sidebar',
        'tone' => 'tone-'.ThemeDeriver::TONES[0],
        'corners' => 'corners-'.array_key_first(ThemeDeriver::CORNERS),
        'heading' => 'heading',
        'font_heading' => 'font-heading',
        'font_body' => 'font-body',
    ];

    $describedBy = static fn (string ...$ids): string => trim(implode(' ', array_filter($ids)));
@endphp

@if ($omarchy !== null && ! $appearance->followsOmarchy())
    @push('head')
        <link rel="stylesheet" href="{{ AppearanceController::omarchyHref($omarchy) }}" data-omarchy-preview>
    @endpush
@endif

@section('title', 'Appearance')
@section('eyebrow', 'Settings')
@section('heading', 'Appearance')

@section('content')
    <div class="stack-lg">
        <nav class="on-this-page" aria-label="On this page">
            <ul>
                <li><a href="#mode-title">Just for you</a></li>
                <li><a href="#preview-title">Preview</a></li>
                <li><a href="#fonts-title">Fonts</a></li>
                <li><a href="#everyone-title">For everyone</a></li>
            </ul>
        </nav>

        @if (session('status'))
            <div class="notice success" role="status">
                <strong>{{ session('status') }}</strong>
            </div>
        @endif

        <form method="post"
              action="{{ route('appearance.update') }}"
              class="stack-lg"
              data-appearance-form
              data-preview-url="{{ route('appearance.preview') }}"
              data-presets="{{ json_encode($presets) }}"
              @if ($preview !== null) data-initial="{{ json_encode($preview) }}" @endif
              @if ($errors->any()) data-keep-choices @endif
              novalidate>
            @csrf

            @include('anvil-ui::partials.error-summary', ['title' => 'Some choices need fixing', 'fields' => $summaryFields])

            {{-- The button belongs to the small form after this one (its "form" attribute): it posts, with the token. --}}
            <p class="muted">These choices are yours, kept in this browser. <button type="submit" class="link-button" form="use-everyone-form">Use the look for everyone</button> to clear them.</p>

            {{-- The person's own mode, sent even while a one-mode theme switches the radios off. A radio, when on, comes later and wins. --}}
            <input type="hidden" name="theme" value="{{ $ownMode }}" data-own-mode>

            {{-- Light or dark --}}
            <section class="panel" aria-labelledby="mode-title">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">Mode</p>
                        <h2 id="mode-title">Light or dark</h2>
                    </div>
                </div>
                <fieldset data-mode-fieldset
                          @if ($locked !== null) disabled @endif
                          @if ($describedBy($locked !== null ? 'mode-note' : '', $errors->has('theme') ? 'theme-error' : '') !== '') aria-describedby="{{ $describedBy($locked !== null ? 'mode-note' : '', $errors->has('theme') ? 'theme-error' : '') }}" @endif>
                    <legend class="visually-hidden">Light or dark</legend>
                    <div class="choice-row">
                        @foreach ($modeLabels as $value => $label)
                            <label class="choice">
                                <input type="radio" name="theme" value="{{ $value }}" id="theme-{{ $value }}" data-label="{{ $label }}" @checked($locked !== null ? $value === $locked : $ownMode === $value)>
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
                <p class="help mode-note" id="mode-note" data-mode-note @if ($locked === null) hidden @endif>{{ $lockNote !== null ? str_replace('{own}', $modeLabels[$ownMode], $lockNote) : '' }}</p>
                @error('theme')
                    <p class="error" id="theme-error">{{ $message }}</p>
                @enderror
            </section>

            {{-- The theme --}}
            <section class="panel" aria-labelledby="theme-title">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">Theme</p>
                        <h2 id="theme-title">Colors and corners</h2>
                    </div>
                </div>
                <fieldset @error('palette') aria-describedby="palette-error" @enderror>
                    <legend class="visually-hidden">Theme</legend>
                    <div class="palette-grid">
                        @foreach ($cards as $key)
                            @php
                                $cardLock = $lockedModeOf($key);
                                $cardNote = $lockNoteOf($key);
                            @endphp
                            <label class="palette-card">
                                <input type="radio" name="palette" value="{{ $key }}" id="palette-{{ $key }}" class="visually-hidden" data-palette-card
                                       data-label="{{ Palettes::label($key) }}"
                                       @if ($cardLock !== null) data-mode-locked="{{ $cardLock }}" data-lock-note="{{ $cardNote }}" @endif
                                       @if ($key === Palettes::OMARCHY && $omarchy !== null) data-href="{{ AppearanceController::omarchyHref($omarchy) }}" @endif
                                       @if ($key === Palettes::CUSTOM) data-page-palette="{{ $unlockedPalette }}" @if ($unlockedHref !== null) data-page-href="{{ $unlockedHref }}" @endif @endif
                                       @checked($chosen === $key)>
                                <span class="palette-body">
                                    <span class="palette-chips" aria-hidden="true">
                                        @if ($key === Palettes::CUSTOM || ($key === Palettes::OMARCHY && $omarchy === null))
                                            <span class="palette-chip dashed"></span>
                                        @else
                                            @foreach ($cardLock !== null ? [$cardLock] : ['light', 'dark'] as $mode)
                                                <span class="palette-chip" data-palette="{{ $key }}" data-theme="{{ $mode }}">
                                                    <span class="chip-sidebar"></span>
                                                    <span class="chip-page"><span class="chip-card"></span><span class="chip-accent"></span></span>
                                                </span>
                                            @endforeach
                                            @if ($cardLock !== null)
                                                <span class="chip-mode-note">{{ $cardLock === 'dark' ? 'Dark only' : 'Light only' }}</span>
                                            @endif
                                        @endif
                                    </span>
                                    <span class="palette-name">{{ Palettes::label($key) }}@if ($key === $everyone->palette) <span class="pill">Default</span>@endif @if ($key === Palettes::OMARCHY) <span class="pill">Linux</span>@endif</span>
                                    <span class="palette-desc">{{ $descriptionOf($key) }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
                @error('palette')
                    <p class="error" id="palette-error">{{ $message }}</p>
                @enderror
            </section>

            {{-- Custom colors. Shown only for the custom theme once the page script runs. --}}
            <section class="panel" aria-labelledby="custom-title" id="custom" data-custom-fields>
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">Custom theme</p>
                        <h2 id="custom-title">Your own colors</h2>
                    </div>
                </div>

                <div class="stack-lg">
                    <div class="field" data-start-from-field hidden>
                        <label for="start-from">Start from</label>
                        <select id="start-from" data-start-from aria-describedby="start-from-help">
                            <option value="">Choose a theme</option>
                            @foreach (Palettes::startingPoints() as $key)
                                <option value="{{ $key }}">{{ Palettes::label($key) }}</option>
                            @endforeach
                        </select>
                        <p class="help" id="start-from-help">Copies that theme's accent, sidebar, tone, heading font and corners into the fields below. A Custom theme always has a light and a dark mode, made from those choices.</p>
                    </div>

                    <div class="form-grid">
                        <div class="field">
                            <label for="accent">Accent color</label>
                            <div class="color-field">
                                <input type="color" id="accent-picker" value="{{ $values['accent_picker'] }}" data-color-picker="accent" aria-label="Pick the accent color">
                                <input type="text" id="accent" name="accent" value="{{ $values['accent'] }}" data-hex="accent"
                                       maxlength="7" spellcheck="false" autocomplete="off" aria-describedby="{{ $describedBy('accent-help', $errors->has('accent') ? 'accent-error' : '') }}"
                                       @error('accent') aria-invalid="true" @enderror>
                            </div>
                            <p class="help" id="accent-help">Used for links, the main button and the current marker.</p>
                            @error('accent')
                                <p class="error" id="accent-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="field">
                            <label for="sidebar">Sidebar color (optional)</label>
                            <div class="color-field">
                                <input type="color" id="sidebar-picker" value="{{ $values['sidebar_picker'] }}" data-color-picker="sidebar" aria-label="Pick the sidebar color">
                                <input type="text" id="sidebar" name="sidebar" value="{{ $values['sidebar'] }}" data-hex="sidebar"
                                       maxlength="7" spellcheck="false" autocomplete="off" aria-describedby="{{ $describedBy('sidebar-help', $errors->has('sidebar') ? 'sidebar-error' : '') }}"
                                       @error('sidebar') aria-invalid="true" @enderror>
                            </div>
                            <p class="help" id="sidebar-help">Leave empty to use a dark shade of the accent.</p>
                            @error('sidebar')
                                <p class="error" id="sidebar-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <fieldset class="field" @error('tone') aria-describedby="tone-error" @enderror>
                            <legend>Page tone</legend>
                            <div class="choice-row">
                                @foreach (ThemeDeriver::TONES as $tone)
                                    <label class="choice">
                                        <input type="radio" name="tone" value="{{ $tone }}" id="tone-{{ $tone }}" @checked($values['tone'] === $tone)>
                                        <span>{{ ucfirst($tone) }}</span>
                                    </label>
                                @endforeach
                            </div>
                            @error('tone')
                                <p class="error" id="tone-error">{{ $message }}</p>
                            @enderror
                        </fieldset>

                        <fieldset class="field" @error('corners') aria-describedby="corners-error" @enderror>
                            <legend>Corners</legend>
                            <div class="choice-row">
                                @foreach (array_keys(ThemeDeriver::CORNERS) as $corners)
                                    <label class="choice">
                                        <input type="radio" name="corners" value="{{ $corners }}" id="corners-{{ $corners }}" @checked($values['corners'] === $corners)>
                                        <span>{{ ucfirst($corners) }}</span>
                                    </label>
                                @endforeach
                            </div>
                            @error('corners')
                                <p class="error" id="corners-error">{{ $message }}</p>
                            @enderror
                        </fieldset>

                        <div class="field">
                            <label for="heading">Heading font for this theme</label>
                            <select id="heading" name="heading" @error('heading') aria-describedby="heading-error" aria-invalid="true" @enderror>
                                @foreach (array_slice(Fonts::HEADINGS, 1) as $key => $label)
                                    <option value="{{ $key }}" @selected($values['heading'] === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('heading')
                                <p class="error" id="heading-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div class="notice info" data-preview-note @if ($preview === null || $preview['adjustments'] === []) hidden @endif>
                        <strong>Adjusted so text stays readable.</strong>
                        The colors below were changed slightly. The hue is kept; only the lightness moved.
                        <ul data-preview-adjustments>
                            @if ($preview !== null)
                                @foreach ($preview['adjustments'] as $message)
                                    <li>{{ $message }}</li>
                                @endforeach
                            @endif
                        </ul>
                    </div>
                    <p class="help" id="preview-problem" role="status" data-preview-problem hidden></p>
                </div>
            </section>

            {{-- The preview: any chosen theme, light and dark (or its one mode), with its accent ramp. --}}
            <section class="panel" aria-labelledby="preview-title">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">Preview</p>
                        <h2 id="preview-title" data-preview-title>How {{ Palettes::label($previewKey) }} looks</h2>
                    </div>
                </div>
                <div class="stack">
                    <p class="muted"><span data-preview-modes>{{ $locked !== null ? ($locked === 'dark' ? 'Dark only.' : 'Light only.') : 'Light and dark.' }}</span> The row of shades is the theme's accent ramp, from 100 (nearest the page) to 900: selected rows use 100, a row under the pointer 200, and the focus outline 800.</p>
                    <div class="preview-grid" data-preview>
                        @foreach (['light' => 'Light', 'dark' => 'Dark'] as $mode => $label)
                            <div class="theme-preview" data-palette="{{ $previewKey }}" data-theme="{{ $mode }}" data-preview-mode="{{ $mode }}" role="group" aria-label="{{ $label }} mode preview" @if ($locked !== null && $locked !== $mode) hidden @endif>
                                <div class="pv-sidebar">
                                    <span class="pv-label">Menu</span>
                                    <span class="pv-item active">Home</span>
                                    <span class="pv-item">Invoices</span>
                                    <span class="pv-item">Reports</span>
                                </div>
                                <div class="pv-main">
                                    <h3>{{ $label }}</h3>
                                    <div class="pv-card">
                                        <p>Body text with a <span class="pv-link">link</span>. <span class="pv-muted">Secondary text.</span></p>
                                        <div class="cluster"><span class="pv-button">Save</span><span class="pv-button pv-focus">Focused</span></div>
                                        <div class="pv-pills">
                                            <span class="status">Sent</span>
                                            <span class="status success">Paid</span>
                                            <span class="status warning">Due soon</span>
                                            <span class="status danger">Overdue</span>
                                        </div>
                                    </div>
                                    <div class="pv-tint selected">A selected row <span class="pv-muted">(100)</span></div>
                                    <div class="pv-tint hover">A row under the pointer <span class="pv-muted">(200)</span></div>
                                    <p class="visually-hidden">Accent shades, from 100 nearest the page to 900 farthest from it.</p>
                                    <div class="ramp" aria-hidden="true">
                                        @foreach (Ramp::STEPS as $step)
                                            <span><i class="r{{ $step }}"></i><b>{{ $step }}</b></span>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>

            {{-- Follow Omarchy: the colors read and the colors used. Shown when Follow Omarchy is chosen. --}}
            @if ($omarchyOffered)
                <section class="panel" aria-labelledby="omarchy-title" data-omarchy-panel @if ($chosen !== Palettes::OMARCHY) hidden @endif>
                    <div class="panel-heading">
                        <div>
                            <p class="eyebrow">Follow Omarchy</p>
                            <h2 id="omarchy-title">{{ $omarchy !== null ? 'From your Omarchy theme, "'.$omarchy->name.'"' : 'Your Omarchy theme' }}</h2>
                        </div>
                    </div>
                    <div class="stack">
                        @if ($omarchy !== null)
                            <p>{{ $name }} read these six colors from your current Omarchy theme and made every other color from them, with the same rules as a Custom theme, so text always stays readable. It looks again each time a page opens, and when this window comes back into focus.</p>
                            <ul class="omarchy-colors">
                                @foreach ($omarchy->rows() as $row)
                                    <li><span class="pair" aria-hidden="true"><i class="om-src-{{ $row['key'] }}"></i><i class="om-use-{{ $row['key'] }}"></i></span><span><strong>{{ $row['label'] }}</strong> {{ $row['read'] }}@if ($row['read'] !== $row['used']) → {{ $row['used'] }}@endif<br><span class="muted">{{ $row['use'] }}</span></span></li>
                                @endforeach
                            </ul>
                            @if ($omarchy->theme->adjustments !== [])
                                <div class="notice info">
                                    <strong>Adjusted so text stays readable.</strong>
                                    The hue is kept; only the lightness moved.
                                    <ul>
                                        @foreach ($omarchy->theme->adjustments as $message)
                                            <li>{{ $message }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        @else
                            <p>Your current Omarchy theme could not be read: it has none of the color files {{ $name }} knows.</p>
                        @endif
                        <p class="muted small">If the theme can't be read, {{ $name }} uses the look for everyone ({{ Palettes::label($everyone->palette === Palettes::OMARCHY ? Palettes::default() : $everyone->palette) }}) until it can.</p>
                    </div>
                </section>
            @endif

            {{-- Fonts: work with every theme --}}
            <section class="panel" aria-labelledby="fonts-title">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">Fonts</p>
                        <h2 id="fonts-title">Headings and body text</h2>
                    </div>
                </div>
                <div class="form-grid">
                    <div class="field">
                        <label for="font-heading">Headings</label>
                        <select id="font-heading" name="font_heading" @error('font_heading') aria-describedby="font-heading-error" aria-invalid="true" @enderror>
                            @foreach (Fonts::HEADINGS as $key => $label)
                                <option value="{{ $key }}" @selected($values['font_heading'] === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('font_heading')
                            <p class="error" id="font-heading-error">{{ $message }}</p>
                        @enderror
                    </div>
                    <div class="field">
                        <label for="font-body">Body text</label>
                        <select id="font-body" name="font_body" aria-describedby="{{ $describedBy('font-body-help', $errors->has('font_body') ? 'font-body-error' : '') }}" @error('font_body') aria-invalid="true" @enderror>
                            @foreach (Fonts::BODIES as $key => $label)
                                <option value="{{ $key }}" @selected($values['font_body'] === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <p class="help" id="font-body-help">The system font is your computer's own interface font. Amounts keep aligned columns in every choice.</p>
                        @error('font_body')
                            <p class="error" id="font-body-error">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </section>

            <div class="cluster">
                <button type="submit" class="button primary">Save appearance</button>
                <a class="button secondary" href="{{ route('appearance.edit') }}">Cancel</a>
            </div>
        </form>

        {{-- "Use the look for everyone": clearing the person's own choices is a change, so it is posted. --}}
        <form id="use-everyone-form" method="post" action="{{ route('appearance.use-everyone') }}" hidden>
            @csrf
        </form>

        {{-- The look for everyone --}}
        @if ($owner)
            <form method="post" action="{{ route('appearance.everyone.update') }}" class="stack-lg" novalidate>
                @csrf

                <section class="panel" aria-labelledby="everyone-title">
                    <div class="panel-heading">
                        <div>
                            <p class="eyebrow">For everyone</p>
                            <h2 id="everyone-title">The look for everyone</h2>
                        </div>
                        <span class="pill">Owner only</span>
                    </div>

                    <div class="stack">
                        @include('anvil-ui::partials.error-summary', ['bag' => 'everyone', 'fields' => [
                            'everyone_palette' => 'everyone-palette',
                            'everyone_theme' => 'everyone-light',
                            'everyone_font_heading' => 'everyone-heading',
                            'everyone_font_body' => 'everyone-body',
                            'everyone' => null,
                        ]])

                        <p>Used on the sign-in and setup pages, and by anyone who hasn't chosen their own look in their browser. A person's own choices still win in the browser they made them in.</p>
                        <p class="for-everyone-now"><strong>Now:</strong> {{ $everyone->describe() }}</p>

                        @php($everyoneErrors = $errors->getBag('everyone'))

                        <div class="form-grid">
                            <div class="field">
                                <label for="everyone-palette">Theme</label>
                                <select id="everyone-palette" name="everyone_palette" aria-describedby="{{ $describedBy('everyone-palette-help', $everyoneErrors->has('everyone_palette') ? 'everyone-palette-error' : '') }}" @if ($everyoneErrors->has('everyone_palette')) aria-invalid="true" @endif>
                                    @foreach ($everyoneChoices as $key => $label)
                                        <option value="{{ $key }}" @selected($everyoneValues['palette'] === $key)>{{ $label }}</option>
                                    @endforeach
                                </select>
                                <p class="help" id="everyone-palette-help">Custom uses your Custom colors as they are when you save.</p>
                                @if ($everyoneErrors->has('everyone_palette'))
                                    <p class="error" id="everyone-palette-error">{{ $everyoneErrors->first('everyone_palette') }}</p>
                                @endif
                            </div>

                            <fieldset class="field" @if ($everyoneErrors->has('everyone_theme')) aria-describedby="everyone-theme-error" @endif>
                                <legend>Light or dark</legend>
                                <div class="choice-row">
                                    @foreach ($modeLabels as $value => $label)
                                        <label class="choice">
                                            <input type="radio" name="everyone_theme" value="{{ $value }}" id="everyone-{{ $value }}" @checked($everyoneValues['theme'] === $value)>
                                            <span>{{ $label }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                @if ($everyoneErrors->has('everyone_theme'))
                                    <p class="error" id="everyone-theme-error">{{ $everyoneErrors->first('everyone_theme') }}</p>
                                @endif
                            </fieldset>

                            <div class="field">
                                <label for="everyone-heading">Headings</label>
                                <select id="everyone-heading" name="everyone_font_heading" @if ($everyoneErrors->has('everyone_font_heading')) aria-describedby="everyone-heading-error" aria-invalid="true" @endif>
                                    @foreach (Fonts::HEADINGS as $key => $label)
                                        <option value="{{ $key }}" @selected($everyoneValues['font_heading'] === $key)>{{ $label }}</option>
                                    @endforeach
                                </select>
                                @if ($everyoneErrors->has('everyone_font_heading'))
                                    <p class="error" id="everyone-heading-error">{{ $everyoneErrors->first('everyone_font_heading') }}</p>
                                @endif
                            </div>

                            <div class="field">
                                <label for="everyone-body">Body text</label>
                                <select id="everyone-body" name="everyone_font_body" @if ($everyoneErrors->has('everyone_font_body')) aria-describedby="everyone-body-error" aria-invalid="true" @endif>
                                    @foreach (Fonts::BODIES as $key => $label)
                                        <option value="{{ $key }}" @selected($everyoneValues['font_body'] === $key)>{{ $label }}</option>
                                    @endforeach
                                </select>
                                @if ($everyoneErrors->has('everyone_font_body'))
                                    <p class="error" id="everyone-body-error">{{ $everyoneErrors->first('everyone_font_body') }}</p>
                                @endif
                            </div>
                        </div>

                        <p class="muted small">Kept in <code>appearance.json</code> in the data folder, beside <code>branding.json</code>. It wins over <code>ANVIL_PALETTE</code> and <code>ANVIL_THEME</code>, which win over the product's own default.</p>

                        <div class="cluster">
                            <button type="submit" class="button secondary">Save for everyone</button>
                        </div>
                    </div>
                </section>
            </form>
        @else
            <section class="panel" aria-labelledby="everyone-title">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">For everyone</p>
                        <h2 id="everyone-title">The look for everyone</h2>
                    </div>
                </div>
                <div class="stack">
                    <p class="for-everyone-now"><strong>{{ $everyone->saved ? 'Set by the owner:' : 'Set for this install:' }}</strong> {{ $everyone->describe() }}</p>
                    @if ($appearance->ownChoices)
                        <p>You are using your own choices in this browser. <button type="submit" class="link-button" form="use-everyone-form">Use the look for everyone instead</button>.</p>
                    @else
                        <p>You are using it in this browser.</p>
                    @endif
                </div>
            </section>
        @endif
    </div>
@endsection
