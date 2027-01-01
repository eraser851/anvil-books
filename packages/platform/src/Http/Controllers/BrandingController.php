<?php

namespace Anvil\Platform\Http\Controllers;

use Anvil\Core\Product;
use Anvil\Platform\Branding;
use Anvil\Platform\ChangeBusinessDetails;
use Anvil\Platform\Http\Requests\Settings\AccentRequest;
use Anvil\Platform\Http\Requests\Settings\BusinessDetailsRequest;
use Anvil\Platform\Http\Requests\Settings\LogoRequest;
use Anvil\Platform\InvalidLogoException;
use Anvil\Platform\LogoImage;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\StorageException;
use Anvil\Platform\Support\BrandLogo;
use Anvil\Ui\Appearance;
use Anvil\Ui\Color;
use DateTimeImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use PDOException;

/**
 * Settings > Branding, for the owner only (the "manage-branding" gate, applied
 * in the routes): the business name and address (with a phone and an email in a
 * product that prints documents), the logo, and the accent color. See Anvil\Platform\Branding for where each is kept.
 *
 * Each of the three has its own form and its own save, so a mistake in one
 * never holds back another. The logo itself is served by logo(), which needs
 * no sign-in because the sign-in page shows it.
 */
class BrandingController
{
    public function __construct(
        private readonly Branding $branding,
        private readonly SettingsStore $settings,
    ) {}

    /** The settings page. */
    public function edit(): View
    {
        $business = $this->settings->business();
        $saved = $this->branding->accent();

        // The default is what the install would use with nothing saved: ANVIL_ACCENT, or the built-in blue.
        $default = Appearance::seedCustom()->accent;

        $accent = $this->typed('accent', $saved ?? '');

        return view('anvil-platform::settings.branding', [
            'values' => [
                'name' => $this->typed('name', $business['name'] ?? ''),
                'address' => $this->typed('address', $business['address'] ?? ''),
                'phone' => $this->typed('phone', $business['phone'] ?? ''),
                'email' => $this->typed('email', $business['email'] ?? ''),
                'accent' => $accent,
                // The color picker cannot be empty, so it shows the color in use.
                'accent_picker' => Color::isHex($accent) ? Color::normalize($accent) : ($saved ?? $default),
            ],
            'printedOn' => Product::printedOn(),
            'defaultAccent' => $default,
            'uploadedLogo' => BrandLogo::uploadedUrl(),
            'configuredLogo' => BrandLogo::configuredUrl(),
            'canProcessLogos' => LogoImage::isAvailable(),
        ]);
    }

    /** Save the business details, changing nothing else in settings.json. */
    public function updateBusiness(BusinessDetailsRequest $request, ChangeBusinessDetails $details): RedirectResponse
    {
        try {
            $details->save($request->validated('name'), $request->validated('address'), $request->contact());
        } catch (StorageException|InvalidArgumentException) {
            // Neither message names a value, but one of them can name a field of
            // the file, so a plain sentence is shown instead.
            return redirect()
                ->route('branding.edit')
                ->withInput()
                ->withErrors(['business' => 'The '.Product::word('organization').' details could not be saved. The settings file in the data folder cannot be read or written, so it was left as it is.']);
        } catch (PDOException $exception) {
            report($exception);

            return redirect()
                ->route('branding.edit')
                ->withInput()
                ->withErrors(['business' => 'The '.Product::word('organization').' details could not be saved, because the database could not be written to. Nothing was changed. Try again.']);
        }

        $saved = Product::printedOn() === null
            ? Product::capitalized('organization').' details saved.'
            : 'The '.Product::word('organization').' details were saved.';

        return redirect()->route('branding.edit')->with('status', $saved);
    }

    /** Check the picture, redraw it as a small PNG and keep that as the logo. */
    public function storeLogo(LogoRequest $request): RedirectResponse
    {
        try {
            $png = LogoImage::reencode((string) $request->file('logo')?->getRealPath());

            $this->branding->saveLogo($png);
        } catch (InvalidLogoException|StorageException $exception) {
            // Both are written in plain words and never repeat the file's name or contents.
            return redirect()->route('branding.edit')->withErrors(['logo' => $exception->getMessage()]);
        }

        return redirect()->route('branding.edit')->with('status', 'Logo saved.');
    }

    /** Delete the uploaded logo. A logo set with ANVIL_LOGO, if there is one, shows again. */
    public function destroyLogo(): RedirectResponse
    {
        $had = $this->branding->hasLogo();

        try {
            $this->branding->removeLogo();
        } catch (StorageException $exception) {
            return redirect()->route('branding.edit')->withErrors(['logo' => $exception->getMessage()]);
        }

        return redirect()->route('branding.edit')->with('status', $had ? 'Logo removed.' : 'There was no uploaded logo to remove.');
    }

    /** Save the accent color, or go back to the default when the field is empty. */
    public function updateAccent(AccentRequest $request): RedirectResponse
    {
        $accent = $request->accent();

        try {
            $this->branding->saveAccent($accent);
        } catch (StorageException $exception) {
            return redirect()->route('branding.edit')->withInput()->withErrors(['accent' => $exception->getMessage()]);
        }

        return redirect()->route('branding.edit')->with('status', $accent === null ? 'The default accent color is back in use.' : 'Accent color saved.');
    }

    /**
     * The uploaded logo, as an image. It starts no session and sets no cookie,
     * so fetching it writes nothing, and it needs no sign-in because the
     * sign-in page shows it. Before setup has finished the whole site goes to
     * setup instead (see InstallGuard).
     *
     * The address carries a fingerprint of the logo (?v=...). A copy is kept
     * for a year only when the address names this exact logo; any other
     * address gets the current logo with a validator (ETag and Last-Modified),
     * so the browser asks again and is told "not modified" when nothing changed.
     */
    public function logo(Request $request): Response
    {
        $png = $this->branding->logoContents();

        if ($png === null) {
            abort(404);
        }

        $version = Branding::versionOf($png);
        $asked = $request->query('v');
        $current = is_string($asked) && hash_equals($version, $asked);

        $response = response($png, 200, [
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
            'ETag' => '"'.$version.'"',
            'Cache-Control' => $current ? 'private, max-age=31536000, immutable' : 'private, no-cache',
        ]);

        $modified = $this->branding->logoModified();

        if ($modified !== null) {
            $response->setLastModified(new DateTimeImmutable('@'.$modified));
        }

        $response->isNotModified($request);

        return $response;
    }

    /**
     * What was typed into a field before a refused save, or else what is saved.
     * A field that was left empty was typed as empty (null); a crafted request
     * can also send a list where text belongs, which counts as nothing typed.
     */
    private function typed(string $field, string $saved): string
    {
        $value = old($field, $saved);

        if ($value === null) {
            return '';
        }

        return is_string($value) ? $value : $saved;
    }
}
