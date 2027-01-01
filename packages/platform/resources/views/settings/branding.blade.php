@extends('anvil-ui::layouts.app')

@use('Anvil\Core\Product')
@use('Anvil\Platform\BusinessContact')
@use('Anvil\Platform\Support\ProductIcons')

{{--
    Settings > Branding: the business name and address (with a phone and an
    email in a product that prints documents), the logo, and the accent color.
    Each part is its own form with its own save button.

    Given by BrandingController:
      values           name, address, phone, email, accent (what is typed or saved) and accent_picker (a full #rrggbb)
      printedOn        what the product prints these details on, or null: then there is no phone and no email
      defaultAccent    the accent used when none is saved
      uploadedLogo     the address of the uploaded logo, or null
      configuredLogo   the address of the logo named by ANVIL_LOGO, or null
      canProcessLogos  false when PHP has no image support
--}}

@section('title', 'Branding')
@section('eyebrow', 'Settings')
@section('heading', 'Branding')

@section('content')
    <div class="stack-lg">
        @if (session('status'))
            <div class="notice success" role="status">
                <strong>{{ session('status') }}</strong>
            </div>
        @endif

        @include('anvil-ui::partials.error-summary', ['title' => 'Some choices need fixing', 'fields' => ['accent' => 'accent', 'business' => null]])

        {{-- Business details --}}
        <section class="panel" aria-labelledby="business-title">
            <div class="panel-heading">
                <div>
                    <h2 id="business-title">{{ Product::capitalized('organization') }} details</h2>
                </div>
            </div>

            <form method="post" action="{{ route('branding.business.update') }}" class="stack" novalidate>
                @csrf

                <x-anvil-ui::field name="name" :label="Product::capitalized('organization').' name'" :value="$values['name']" autocomplete="organization" maxlength="150" required
                         :help="trim('Shown at the top of each page on a wide screen, and at the top of a printed page. '.Product::word('organization_help'))" />

                <div class="field">
                    <label for="field-address">Address <span class="muted">(optional)</span></label>
                    <textarea id="field-address"
                              name="address"
                              rows="3"
                              autocomplete="street-address"
                              aria-describedby="field-address-help @error('address') field-address-error @enderror"
                              @error('address') aria-invalid="true" @enderror>{{ $values['address'] }}</textarea>
                    <p class="help" id="field-address-help">Leave this empty if you do not want an address on file.</p>
                    @error('address')
                        <p class="error" id="field-address-error">{{ $message }}</p>
                    @enderror
                </div>

                @if ($printedOn !== null)
                    <x-anvil-ui::field name="phone" label="Phone" type="tel" :value="$values['phone']" optional autocomplete="tel" :maxlength="BusinessContact::PHONE_LIMIT"
                             :help="'Printed under the address on '.$printedOn.'.'" />

                    <x-anvil-ui::field name="email" label="Email" type="email" :value="$values['email']" optional autocomplete="email" :maxlength="BusinessContact::EMAIL_LIMIT"
                             help="Printed with the phone. Documents already issued keep what they had. Leave either empty to print nothing." />
                @endif

                <div class="cluster">
                    <button type="submit" class="button primary">Save {{ Product::word('organization') }} details</button>
                </div>
            </form>
        </section>

        {{-- Logo --}}
        <section class="panel" aria-labelledby="logo-title">
            <div class="panel-heading">
                <div>
                    <h2 id="logo-title">Your logo</h2>
                </div>
            </div>

            <div class="stack">
                @if ($uploadedLogo !== null)
                    <div class="logo-preview">
                        <img src="{{ $uploadedLogo }}" alt="Your uploaded logo">
                    </div>
                    <p class="help">This is the logo shown beside the name in the sidebar, and on the sign-in page.</p>
                @elseif ($configuredLogo !== null)
                    <div class="logo-preview">
                        <img src="{{ $configuredLogo }}" alt="The logo set for this installation">
                    </div>
                    <p class="help">This logo comes from the installation's own settings. Uploading a logo here replaces it; removing the upload brings it back.</p>
                @else
                    <div class="empty-state">
                        @include('anvil-ui::partials.illustration', ['name' => 'branding'])
                        <p>There is no logo yet, so pages show {{ ProductIcons::exist() ? config('anvil.name')."'s own icon beside the name" : 'the name on its own' }}.</p>
                    </div>
                @endif

                @unless ($canProcessLogos)
                    <div class="notice warning" role="status">
                        <strong>Logos cannot be uploaded here</strong>
                        PHP on this server has no image support (the gd extension), so a picture cannot be checked and resized.
                    </div>
                @endunless

                <form method="post" action="{{ route('branding.logo.update') }}" enctype="multipart/form-data" class="stack" novalidate>
                    @csrf

                    <div class="field">
                        <label for="field-logo">Choose a picture</label>
                        <input id="field-logo"
                               type="file"
                               name="logo"
                               accept="image/png,image/jpeg,image/webp"
                               aria-describedby="field-logo-help @error('logo') field-logo-error @enderror"
                               @error('logo') aria-invalid="true" @enderror
                               @disabled(! $canProcessLogos)>
                        <p class="help" id="field-logo-help">A PNG, JPEG or WebP picture of 1 MB or less. It is checked, then redrawn as a PNG no larger than 1024 pixels on its longest side. Details hidden in the file, such as where a photo was taken, are removed. The logo stays on this computer or server.</p>
                        @error('logo')
                            <p class="error" id="field-logo-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="cluster">
                        <button type="submit" class="button primary" @disabled(! $canProcessLogos)>Upload logo</button>
                    </div>
                </form>

                @if ($uploadedLogo !== null)
                    <form method="post" action="{{ route('branding.logo.destroy') }}">
                        @csrf
                        @method('delete')
                        <button type="submit" class="button secondary">Remove logo</button>
                    </form>
                @elseif ($configuredLogo !== null)
                    <details class="disclosure server-help">
                        <summary>On a server</summary>
                        <p>The logo shown now is the one named by <code>ANVIL_LOGO</code> in the environment.</p>
                    </details>
                @endif
            </div>
        </section>

        {{-- Accent color --}}
        <section class="panel" aria-labelledby="accent-title">
            <div class="panel-heading">
                <div>
                    <h2 id="accent-title">Accent color</h2>
                </div>
            </div>

            <form method="post" action="{{ route('branding.accent.update') }}" class="stack" data-branding-form novalidate>
                @csrf

                <div class="field">
                    <label for="accent">Accent color</label>
                    <div class="color-field">
                        <input type="color" id="accent-picker" value="{{ $values['accent_picker'] }}" data-color-picker="accent" aria-label="Pick the accent color">
                        <input type="text" id="accent" name="accent" value="{{ $values['accent'] }}" data-hex="accent"
                               maxlength="7" spellcheck="false" autocomplete="off" placeholder="{{ $defaultAccent }}"
                               aria-describedby="accent-help @error('accent') accent-error @enderror"
                               @error('accent') aria-invalid="true" @enderror>
                    </div>
                    <p class="help" id="accent-help">The color a person's own Custom theme starts from in Appearance. It does not change the twelve ready-made themes. Leave the box empty to use the default, {{ $defaultAccent }}. A color that is too light to read as links and buttons on a white page is not accepted; the message names the closest one that works.</p>
                    @error('accent')
                        <p class="error" id="accent-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="cluster">
                    <button type="submit" class="button primary">Save accent color</button>
                </div>
            </form>
        </section>
    </div>
@endsection
