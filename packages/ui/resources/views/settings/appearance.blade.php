@extends('anvil-ui::layouts.app')

@use('Anvil\Ui\Fonts')
@use('Anvil\Ui\Palettes')
@use('Anvil\Ui\ThemeDeriver')

@section('title', 'Appearance')
@section('eyebrow', 'Settings')
@section('heading', 'Appearance')

@section('content')
    <form method="post"
          action="{{ route('appearance.update') }}"
          class="stack-lg"
          data-appearance-form
          data-preview-url="{{ route('appearance.preview') }}"
          data-presets="{{ json_encode($presets) }}"
          @if ($preview !== null) data-initial="{{ json_encode($preview) }}" @endif
          novalidate>
        @csrf

        @if (session('status'))
            <div class="notice success" role="status">
                <strong>{{ session('status') }}</strong>
            </div>
        @endif

        @if ($errors->any())
            <div class="notice danger" role="alert">
                <strong>Some choices need fixing</strong>
                <ul>
                    @foreach ($errors->all() as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- Light or dark --}}
        <section class="panel" aria-labelledby="mode-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Mode</p>
                    <h2 id="mode-title">Light or dark</h2>
                </div>
            </div>
            <fieldset>
                <legend class="visually-hidden">Light or dark</legend>
                <div class="choice-row">
                    @foreach (['light' => 'Light', 'dark' => 'Dark', 'system' => 'Follow the device'] as $value => $label)
                        <label class="choice">
                            <input type="radio" name="theme" value="{{ $value }}" @checked($values['theme'] === $value)>
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
        </section>

        {{-- The theme --}}
        <section class="panel" aria-labelledby="theme-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Theme</p>
                    <h2 id="theme-title">Colors and corners</h2>
                </div>
            </div>
            <fieldset>
                <legend class="visually-hidden">Theme</legend>
                <div class="palette-grid">
                    @foreach ($cards as $key)
                        <label class="palette-card">
                            <input type="radio" name="palette" value="{{ $key }}" class="visually-hidden" @checked($values['palette'] === $key)>
                            <span class="palette-body">
                                <span class="palette-chips" aria-hidden="true">
                                    @if ($key === Palettes::CUSTOM)
                                        <span class="palette-chip dashed"></span>
                                    @else
                                        @foreach (['light', 'dark'] as $mode)
                                            <span class="palette-chip" data-palette="{{ $key }}" data-theme="{{ $mode }}">
                                                <span class="chip-sidebar"></span>
                                                <span class="chip-page"><span class="chip-card"></span><span class="chip-accent"></span></span>
                                            </span>
                                        @endforeach
                                    @endif
                                </span>
                                <span class="palette-name">{{ Palettes::label($key) }}</span>
                                <span class="palette-desc">{{ Palettes::description($key) }}</span>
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
                    <select id="start-from" data-start-from>
                        <option value="">Choose a theme to copy its choices</option>
                        @foreach (Palettes::keys() as $key)
                            <option value="{{ $key }}">{{ Palettes::label($key) }}</option>
                        @endforeach
                    </select>
                    <p class="help">Copies that theme's accent, sidebar, tone, heading font and corners into the fields below.</p>
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label for="accent">Accent color</label>
                        <div class="color-field">
                            <input type="color" id="accent-picker" value="{{ $values['accent_picker'] }}" data-color-picker="accent" aria-label="Pick the accent color">
                            <input type="text" id="accent" name="accent" value="{{ $values['accent'] }}" data-hex="accent"
                                   maxlength="7" spellcheck="false" autocomplete="off" aria-describedby="accent-help @error('accent') accent-error @enderror"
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
                                   maxlength="7" spellcheck="false" autocomplete="off" placeholder="Matches the accent" aria-describedby="sidebar-help @error('sidebar') sidebar-error @enderror"
                                   @error('sidebar') aria-invalid="true" @enderror>
                        </div>
                        <p class="help" id="sidebar-help">Leave empty to use a dark shade of the accent.</p>
                        @error('sidebar')
                            <p class="error" id="sidebar-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <fieldset class="field">
                        <legend>Page tone</legend>
                        <div class="choice-row">
                            @foreach (ThemeDeriver::TONES as $tone)
                                <label class="choice">
                                    <input type="radio" name="tone" value="{{ $tone }}" @checked($values['tone'] === $tone)>
                                    <span>{{ ucfirst($tone) }}</span>
                                </label>
                            @endforeach
                        </div>
                        @error('tone')
                            <p class="error">{{ $message }}</p>
                        @enderror
                    </fieldset>

                    <fieldset class="field">
                        <legend>Corners</legend>
                        <div class="choice-row">
                            @foreach (array_keys(ThemeDeriver::CORNERS) as $corners)
                                <label class="choice">
                                    <input type="radio" name="corners" value="{{ $corners }}" @checked($values['corners'] === $corners)>
                                    <span>{{ ucfirst($corners) }}</span>
                                </label>
                            @endforeach
                        </div>
                        @error('corners')
                            <p class="error">{{ $message }}</p>
                        @enderror
                    </fieldset>

                    <div class="field">
                        <label for="heading">Heading font for this theme</label>
                        <select id="heading" name="heading">
                            @foreach (array_slice(Fonts::HEADINGS, 1) as $key => $label)
                                <option value="{{ $key }}" @selected($values['heading'] === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('heading')
                            <p class="error">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div class="stack" aria-live="polite">
                    <h3 id="preview-title">Preview</h3>
                    <div class="preview-grid" aria-labelledby="preview-title" role="group">
                        @foreach (['light' => 'Light mode', 'dark' => 'Dark mode'] as $mode => $label)
                            <div class="theme-preview" data-preview-mode="{{ $mode }}" role="group" aria-label="{{ $label }} preview">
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
                                        <span class="pv-button">Save</span>
                                        <div class="pv-pills">
                                            <span class="status">Sent</span>
                                            <span class="status success">Paid</span>
                                            <span class="status warning">Due soon</span>
                                            <span class="status danger">Overdue</span>
                                        </div>
                                    </div>
                                    <div class="pv-tint">A selected row</div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <p class="help" data-preview-used></p>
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
                    <p class="error" data-preview-problem hidden></p>
                </div>
            </div>
        </section>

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
                    <select id="font-heading" name="font_heading">
                        @foreach (Fonts::HEADINGS as $key => $label)
                            <option value="{{ $key }}" @selected($values['font_heading'] === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('font_heading')
                        <p class="error">{{ $message }}</p>
                    @enderror
                </div>
                <div class="field">
                    <label for="font-body">Body text</label>
                    <select id="font-body" name="font_body">
                        @foreach (Fonts::BODIES as $key => $label)
                            <option value="{{ $key }}" @selected($values['font_body'] === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <p class="help">The system font is your computer's own interface font. Amounts keep aligned columns in every choice.</p>
                    @error('font_body')
                        <p class="error">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </section>

        <div class="cluster">
            <button type="submit" class="button primary">Save appearance</button>
            <a class="button secondary" href="{{ route('appearance.edit') }}">Cancel</a>
        </div>
    </form>
@endsection
