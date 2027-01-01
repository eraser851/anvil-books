<?php

namespace Tests\Feature;

use Anvil\Platform\Branding;
use Anvil\Platform\LogoImage;
use Anvil\Platform\SettingsStore;
use Anvil\Ui\ThemeDeriver;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTheOwner;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\MakesImages;
use Tests\TestCase;

/**
 * Settings > Branding: the business name and address, the logo, and the accent color.
 * The phone and the email have a test of their own, BusinessContactTest.
 */
class BrandingPageTest extends TestCase
{
    use ActsAsTheOwner;
    use AssertsStrictMarkup;
    use MakesImages;
    use RunsOnEngines;

    private const SECRET = 'Zx9-database-pass-Qw3';

    private function settings(): SettingsStore
    {
        return app(SettingsStore::class);
    }

    private function branding(): Branding
    {
        return app(Branding::class);
    }

    /** @return array<string, mixed> */
    private function serverSettings(): array
    {
        return [
            'database' => ['driver' => 'mysql', 'host' => 'db.example.test', 'port' => 3306, 'database' => 'books', 'username' => 'books', 'password' => self::SECRET],
            'business' => ['name' => 'Test Studio', 'address' => '1 Test Lane'],
            'chart_of_accounts' => 'import-later',
        ];
    }

    private function upload(string $contents, string $name = 'logo.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $contents);
    }

    private function skipWithoutGd(): void
    {
        if (! LogoImage::isAvailable()) {
            $this->markTestSkipped('PHP has no gd extension here, so pictures cannot be processed.');
        }
    }

    // The page

    public function test_the_page_shows_all_three_parts(): void
    {
        $this->settings()->write($this->serverSettings());

        $this->get('/settings/branding')
            ->assertOk()
            ->assertSee('Business details')
            ->assertSee('Your logo')
            ->assertSee('Accent color')
            ->assertSee('name="name"', false)
            ->assertSee('value="Test Studio"', false)
            ->assertSee('1 Test Lane')
            ->assertSee('type="file"', false)
            ->assertSee('type="color"', false)
            ->assertSee('name="accent"', false)
            ->assertSee('enctype="multipart/form-data"', false);
    }

    public function test_the_page_is_in_the_sidebar_next_to_appearance(): void
    {
        $html = $this->get('/settings/branding')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(route('branding.edit'), '~').'"\s+aria-current="page"\s*>Branding</a>~', $html);
        $this->assertStringContainsString('>Appearance</a>', $html);
        $this->assertLessThan(strpos($html, '>Branding</a>'), strpos($html, '>Appearance</a>'));
    }

    public function test_the_other_pages_link_to_it_without_marking_it_current(): void
    {
        $html = $this->get('/settings/appearance')->assertOk()->getContent();

        $this->assertStringContainsString('href="'.route('branding.edit').'"', $html);
        $this->assertDoesNotMatchRegularExpression('~href="'.preg_quote(route('branding.edit'), '~').'"\s+aria-current~', $html);

        $this->get('/settings/about')->assertOk()->assertSee('href="'.route('branding.edit').'"', false);
    }

    public function test_it_needs_a_signed_in_person(): void
    {
        auth()->logout();

        foreach ([
            ['get', '/settings/branding'],
            ['post', '/settings/branding/business'],
            ['post', '/settings/branding/logo'],
            ['delete', '/settings/branding/logo'],
            ['post', '/settings/branding/accent'],
        ] as [$method, $address]) {
            $this->{$method}($address, [])->assertRedirect(route('login'));
        }
    }

    public function test_a_signed_out_visitor_changes_nothing(): void
    {
        $this->settings()->write($this->serverSettings());
        $this->branding()->saveAccent('#2b6644');
        $this->skipWithoutGd();
        $this->branding()->saveLogo($this->pngImage());
        $before = (string) file_get_contents($this->settings()->path());

        auth()->logout();

        $this->post('/settings/branding/business', ['name' => 'Hacked'])->assertRedirect(route('login'));
        $this->post('/settings/branding/accent', ['accent' => '#000000'])->assertRedirect(route('login'));
        $this->delete('/settings/branding/logo')->assertRedirect(route('login'));

        $this->assertSame($before, file_get_contents($this->settings()->path()));
        $this->assertSame('#2b6644', $this->branding()->accent());
        $this->assertTrue($this->branding()->hasLogo());
    }

    // Business details

    public function test_changing_the_business_name_and_address_keeps_every_other_field_byte_for_byte(): void
    {
        $settings = $this->serverSettings();
        $settings['database']['password'] = 'p@ss/w\\rd "quoted" café 日本語';
        $this->settings()->write($settings);
        $before = (string) file_get_contents($this->settings()->path());

        $this->post('/settings/branding/business', ['name' => 'Harbor Light Studio', 'address' => "9 Dock Road\nHarbor Town"])
            ->assertRedirect(route('branding.edit'))
            ->assertSessionHas('status', 'The business details were saved.')
            ->assertSessionHasNoErrors();

        $after = (string) file_get_contents($this->settings()->path());

        $this->assertSame($settings['database'], $this->settings()->read()['database']);
        $this->assertSame('import-later', $this->settings()->read()['chart_of_accounts']);
        $this->assertSame(['name' => 'Harbor Light Studio', 'address' => "9 Dock Road\nHarbor Town"], $this->settings()->business());

        // Cut the business section out of both files: what is left is identical.
        $cut = static fn (string $text): string => (string) preg_replace('/"business": \{.*?\n    \},?\n/s', '', $text);

        $this->assertNotSame($cut($before), $before, 'the test does cut something');
        $this->assertSame($cut($before), $cut($after));
    }

    public function test_the_new_name_shows_on_the_home_page_and_in_the_form(): void
    {
        $this->settings()->write($this->serverSettings());

        $this->post('/settings/branding/business', ['name' => 'Harbor Light Studio', 'address' => '']);

        $this->get('/')->assertOk()->assertSee('<p class="organization">Harbor Light Studio</p>', false);
        $this->get('/settings/branding')->assertOk()->assertSee('value="Harbor Light Studio"', false);
        $this->assertSame(['name' => 'Harbor Light Studio', 'address' => null], $this->settings()->business());
    }

    public function test_the_business_name_is_required_and_limited(): void
    {
        $this->settings()->write($this->serverSettings());
        $before = (string) file_get_contents($this->settings()->path());

        $this->post('/settings/branding/business', ['name' => '', 'address' => 'x'])->assertSessionHasErrors('name');
        $this->post('/settings/branding/business', ['name' => '   ', 'address' => 'x'])->assertSessionHasErrors('name');
        $this->post('/settings/branding/business', ['name' => str_repeat('n', 151)])->assertSessionHasErrors('name');
        $this->post('/settings/branding/business', ['name' => 'Fine', 'address' => str_repeat('a', 501)])->assertSessionHasErrors('address');
        $this->post('/settings/branding/business', ['name' => ['Studio']])->assertSessionHasErrors('name');

        $this->assertSame($before, file_get_contents($this->settings()->path()));
    }

    public function test_a_refused_business_form_shows_the_message_and_keeps_what_was_typed(): void
    {
        $this->settings()->write($this->serverSettings());

        $response = $this->followingRedirects()
            ->from('/settings/branding')
            ->post('/settings/branding/business', ['name' => '', 'address' => 'Typed address']);

        $response->assertOk()->assertSee('Enter the name of your business.')->assertSee('Typed address');
        $this->assertStrictMarkup($response->getContent(), 'branding page with errors');
    }

    public function test_a_refused_empty_name_is_shown_empty_and_not_replaced_by_the_saved_one(): void
    {
        $this->settings()->write($this->serverSettings());

        $html = $this->followingRedirects()
            ->from('/settings/branding')
            ->post('/settings/branding/business', ['name' => '', 'address' => 'Typed address'])
            ->getContent();

        $this->assertStringContainsString('name="name"', $html);
        $this->assertStringNotContainsString('value="Test Studio"', $html);
    }

    public function test_lists_sent_where_text_belongs_do_not_break_the_page(): void
    {
        $this->settings()->write($this->serverSettings());

        foreach ([
            ['/settings/branding/business', ['name' => ['a'], 'address' => ['b']]],
            ['/settings/branding/accent', ['accent' => ['#c0392b']]],
        ] as [$address, $input]) {
            $this->followingRedirects()
                ->from('/settings/branding')
                ->post($address, $input)
                ->assertOk()
                ->assertSee('Some choices need fixing');
        }
    }

    public function test_extra_fields_in_the_business_form_cannot_reach_the_settings_file(): void
    {
        $this->settings()->write($this->serverSettings());

        $this->post('/settings/branding/business', [
            'name' => 'Harbor Light Studio',
            'address' => '',
            'database' => ['driver' => 'sqlite', 'file' => 'evil.sqlite'],
            'chart_of_accounts' => 'empty',
            'password' => 'x',
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->serverSettings()['database'], $this->settings()->read()['database']);
        $this->assertSame('import-later', $this->settings()->read()['chart_of_accounts']);
        $this->assertSame(['business', 'chart_of_accounts', 'database'], collect(array_keys($this->settings()->read()))->sort()->values()->all());
    }

    public function test_a_damaged_settings_file_is_left_alone_and_the_person_is_told(): void
    {
        file_put_contents($this->settings()->path(), '{ "database": { "password": "'.self::SECRET.'"');

        $response = $this->followingRedirects()
            ->from('/settings/branding')
            ->post('/settings/branding/business', ['name' => 'New Name', 'address' => '']);

        $response->assertOk()->assertSee('The business details could not be saved.');
        $response->assertDontSee(self::SECRET);
        $this->assertSame('{ "database": { "password": "'.self::SECRET.'"', file_get_contents($this->settings()->path()));
    }

    public function test_the_form_works_when_setup_left_no_business_section(): void
    {
        $this->get('/settings/branding')->assertOk()->assertSee('name="name"', false);

        $this->post('/settings/branding/business', ['name' => 'First Name', 'address' => ''])->assertSessionHasNoErrors();

        $this->assertSame(['name' => 'First Name', 'address' => null], $this->settings()->business());
    }

    // Logo

    public function test_a_real_png_jpeg_or_webp_is_accepted_and_stored_as_a_png(): void
    {
        $this->skipWithoutGd();

        foreach ([['pngImage', 'logo.png'], ['jpegImage', 'logo.jpg'], ['webpImage', 'logo.webp']] as [$maker, $name]) {
            $this->post('/settings/branding/logo', ['logo' => $this->upload($this->$maker(120, 60), $name)])
                ->assertRedirect(route('branding.edit'))
                ->assertSessionHas('status', 'Logo saved.')
                ->assertSessionHasNoErrors();

            $stored = (string) $this->branding()->logoContents();

            $this->assertSame(['width' => 120, 'height' => 60, 'type' => IMAGETYPE_PNG], $this->sizeOf($stored), $name);
            $this->assertFileExists($this->dataDirectory().DIRECTORY_SEPARATOR.'branding'.DIRECTORY_SEPARATOR.'logo.png');
        }
    }

    public function test_the_stored_logo_is_redrawn_capped_and_stripped_of_metadata(): void
    {
        $this->skipWithoutGd();

        $source = $this->withPngTextChunk($this->pngImage(2400, 1200), 'Location', 'secret-place-4417');

        $this->post('/settings/branding/logo', ['logo' => $this->upload($source)])->assertSessionHasNoErrors();

        $stored = (string) $this->branding()->logoContents();

        $this->assertSame(['width' => 1024, 'height' => 512, 'type' => IMAGETYPE_PNG], $this->sizeOf($stored));
        $this->assertStringNotContainsString('secret-place-4417', $stored);
        $this->assertNotContains('tEXt', $this->pngChunkTypes($stored));
    }

    public function test_a_jpegs_metadata_does_not_survive(): void
    {
        $this->skipWithoutGd();

        $source = $this->withJpegExif($this->withJpegComment($this->jpegImage(), 'secret-comment-4417'), 'camera-serial-4417');

        $this->post('/settings/branding/logo', ['logo' => $this->upload($source, 'photo.jpg')])->assertSessionHasNoErrors();

        $stored = (string) $this->branding()->logoContents();

        $this->assertStringNotContainsString('secret-comment-4417', $stored);
        $this->assertStringNotContainsString('camera-serial-4417', $stored);
    }

    public function test_a_fake_image_with_a_png_name_is_refused_and_nothing_is_stored(): void
    {
        $this->skipWithoutGd();

        $response = $this->post('/settings/branding/logo', ['logo' => $this->upload('This is only text.', 'logo.png')]);

        $response->assertRedirect(route('branding.edit'));
        $response->assertSessionHasErrors(['logo' => 'The file is not a PNG, JPEG or WebP picture. Choose another file.']);
        $this->assertFalse($this->branding()->hasLogo());
        $this->assertFileDoesNotExist($this->branding()->logoPath());
    }

    public function test_the_browsers_claimed_type_is_not_trusted(): void
    {
        $this->skipWithoutGd();

        // Sent as image/png with a .png name, but it is a web page.
        $file = UploadedFile::fake()->createWithContent('logo.png', '<html><script>alert(1)</script></html>');

        $this->post('/settings/branding/logo', ['logo' => new UploadedFile($file->getPathname(), 'logo.png', 'image/png', null, true)])
            ->assertSessionHasErrors('logo');

        $this->assertFalse($this->branding()->hasLogo());
    }

    public function test_an_svg_is_refused(): void
    {
        $this->skipWithoutGd();

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>';

        $this->post('/settings/branding/logo', ['logo' => $this->upload($svg, 'logo.svg')])->assertSessionHasErrors('logo');

        $this->assertFalse($this->branding()->hasLogo());
    }

    public function test_a_gif_is_refused(): void
    {
        $this->skipWithoutGd();

        $this->post('/settings/branding/logo', ['logo' => $this->upload($this->gifImage(), 'logo.gif')])->assertSessionHasErrors('logo');

        $this->assertFalse($this->branding()->hasLogo());
    }

    public function test_an_oversize_file_is_refused(): void
    {
        $this->skipWithoutGd();

        // 1025 kilobytes of a real picture followed by padding.
        $big = $this->pngImage().str_repeat('x', 1025 * 1024);

        $this->post('/settings/branding/logo', ['logo' => $this->upload($big)])
            ->assertSessionHasErrors(['logo' => 'The logo is larger than 1 MB. Choose a smaller picture.']);

        $this->assertFalse($this->branding()->hasLogo());
    }

    public function test_a_file_of_exactly_one_megabyte_is_accepted(): void
    {
        $this->skipWithoutGd();

        $png = $this->pngImage();
        $exact = $png.str_repeat("\0", LogoImage::MAX_BYTES - strlen($png));

        $this->post('/settings/branding/logo', ['logo' => $this->upload($exact)])->assertSessionHasNoErrors();

        $this->assertTrue($this->branding()->hasLogo());
    }

    public function test_a_missing_file_is_refused(): void
    {
        $this->post('/settings/branding/logo', [])->assertSessionHasErrors(['logo' => 'Choose a PNG, JPEG or WebP picture to upload.']);
        $this->post('/settings/branding/logo', ['logo' => 'logo.png'])->assertSessionHasErrors('logo');
        $this->post('/settings/branding/logo', ['logo' => ['x']])->assertSessionHasErrors('logo');

        $this->assertFalse($this->branding()->hasLogo());
    }

    public function test_a_failed_upload_is_refused_with_a_plain_message(): void
    {
        $broken = new UploadedFile($this->dataDirectory().DIRECTORY_SEPARATOR.'nothing.png', 'logo.png', 'image/png', UPLOAD_ERR_PARTIAL, true);

        $this->post('/settings/branding/logo', ['logo' => $broken])
            ->assertSessionHasErrors(['logo' => 'The picture could not be uploaded. Try a smaller file: logos up to 1 MB are accepted here, and the server may allow less.']);
    }

    public function test_a_new_upload_replaces_the_logo(): void
    {
        $this->skipWithoutGd();

        $this->post('/settings/branding/logo', ['logo' => $this->upload($this->pngImage(100, 50))]);
        $first = $this->branding()->logoVersion();

        $this->post('/settings/branding/logo', ['logo' => $this->upload($this->pngImage(50, 100, transparent: true))]);

        $this->assertNotSame($first, $this->branding()->logoVersion());
        $this->assertSame(['width' => 50, 'height' => 100, 'type' => IMAGETYPE_PNG], $this->sizeOf((string) $this->branding()->logoContents()));
    }

    public function test_a_refused_upload_keeps_the_logo_that_was_there(): void
    {
        $this->skipWithoutGd();

        $this->post('/settings/branding/logo', ['logo' => $this->upload($this->pngImage(100, 50))]);
        $before = $this->branding()->logoContents();

        $this->post('/settings/branding/logo', ['logo' => $this->upload('not a picture')])->assertSessionHasErrors('logo');

        $this->assertSame($before, $this->branding()->logoContents());
    }

    public function test_the_page_shows_a_refused_logo_message_and_stays_clean(): void
    {
        $this->skipWithoutGd();

        $response = $this->followingRedirects()
            ->from('/settings/branding')
            ->post('/settings/branding/logo', ['logo' => $this->upload('not a picture')]);

        $response->assertOk()->assertSee('The file is not a PNG, JPEG or WebP picture.');
        $this->assertStrictMarkup($response->getContent(), 'branding page after a refused logo');
    }

    public function test_remove_logo_deletes_the_file_and_the_page_says_so(): void
    {
        $this->skipWithoutGd();

        $this->branding()->saveLogo($this->pngImage());

        $this->get('/settings/branding')->assertOk()->assertSee('Remove logo');

        $this->delete('/settings/branding/logo')
            ->assertRedirect(route('branding.edit'))
            ->assertSessionHas('status', 'Logo removed.');

        $this->assertFalse($this->branding()->hasLogo());
        $this->assertFileDoesNotExist($this->branding()->logoPath());

        $this->get('/settings/branding')->assertOk()->assertDontSee('Remove logo')->assertSee('There is no logo yet');
    }

    public function test_removing_when_there_is_no_logo_says_so_and_changes_nothing(): void
    {
        $this->delete('/settings/branding/logo')
            ->assertRedirect(route('branding.edit'))
            ->assertSessionHas('status', 'There was no uploaded logo to remove.');
    }

    public function test_removing_the_logo_does_not_touch_the_accent_or_the_settings_file(): void
    {
        $this->skipWithoutGd();

        $this->settings()->write($this->serverSettings());
        $this->branding()->saveAccent('#2b6644');
        $this->branding()->saveLogo($this->pngImage());
        $before = (string) file_get_contents($this->settings()->path());

        $this->delete('/settings/branding/logo');

        $this->assertSame('#2b6644', $this->branding()->accent());
        $this->assertSame($before, file_get_contents($this->settings()->path()));
    }

    public function test_the_remove_button_is_a_delete_form_with_a_csrf_token(): void
    {
        $this->skipWithoutGd();

        $this->branding()->saveLogo($this->pngImage());

        $html = $this->get('/settings/branding')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<form method="post" action="'.preg_quote(route('branding.logo.destroy'), '~').'">\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="_method" value="delete"~i', $html);
    }

    // Accent color

    public function test_a_readable_accent_is_saved_in_lower_case_and_confirmed(): void
    {
        $this->post('/settings/branding/accent', ['accent' => '#C0392B'])
            ->assertRedirect(route('branding.edit'))
            ->assertSessionHas('status', 'Accent color saved.')
            ->assertSessionHasNoErrors();

        $this->assertSame('#c0392b', $this->branding()->accent());
        $this->assertSame(['accent' => '#c0392b'], json_decode((string) file_get_contents($this->branding()->path()), true));
    }

    public function test_a_three_digit_accent_is_written_out_in_full(): void
    {
        $this->post('/settings/branding/accent', ['accent' => '#036'])->assertSessionHasNoErrors();

        $this->assertSame('#003366', $this->branding()->accent());
    }

    public function test_the_accent_becomes_the_color_a_first_custom_theme_starts_from(): void
    {
        config(['anvil.accent' => '#7a39b2']);

        $this->get('/settings/appearance')->assertSee('id="accent" name="accent" value="#7a39b2"', false);

        $this->post('/settings/branding/accent', ['accent' => '#2b6644'])->assertSessionHasNoErrors();

        $this->get('/settings/appearance')
            ->assertOk()
            ->assertSee('id="accent" name="accent" value="#2b6644"', false)
            ->assertDontSee('value="#7a39b2"', false);
    }

    public function test_a_custom_theme_a_person_already_saved_is_not_changed_by_the_install_accent(): void
    {
        $this->post('/settings/branding/accent', ['accent' => '#2b6644']);

        $this->withCookie('anvil_custom', '{"accent":"#c0392b","sidebar":null,"tone":"warm","heading":"inter","corners":"soft"}')
            ->withUnencryptedCookies(['anvil_palette' => 'custom'])
            ->get('/settings/appearance')
            ->assertOk()
            ->assertSee('id="accent" name="accent" value="#c0392b"', false);
    }

    public function test_the_branding_page_shows_the_saved_accent_and_the_default(): void
    {
        config(['anvil.accent' => '#7a39b2']);

        $this->get('/settings/branding')
            ->assertOk()
            ->assertSee('placeholder="#7a39b2"', false)
            ->assertSee('use the default, #7a39b2', false)
            ->assertSee('id="accent-picker" value="#7a39b2"', false);

        $this->post('/settings/branding/accent', ['accent' => '#2b6644']);

        $this->get('/settings/branding')
            ->assertOk()
            ->assertSee('id="accent" name="accent" value="#2b6644"', false)
            ->assertSee('id="accent-picker" value="#2b6644"', false);
    }

    public function test_an_empty_accent_goes_back_to_the_default(): void
    {
        $this->branding()->saveAccent('#2b6644');

        $this->post('/settings/branding/accent', ['accent' => ''])
            ->assertRedirect(route('branding.edit'))
            ->assertSessionHas('status', 'The default accent color is back in use.');

        $this->assertNull($this->branding()->accent());
        $this->assertFileDoesNotExist($this->branding()->path());

        config(['anvil.accent' => '#7a39b2']);
        $this->get('/settings/appearance')->assertSee('id="accent" name="accent" value="#7a39b2"', false);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function notColors(): array
    {
        return [
            'a name' => ['red'],
            'too few digits' => ['#12'],
            'too many digits' => ['#1234567'],
            'not hex' => ['#gggggg'],
            'a css function' => ['rgb(0,0,0)'],
            'a way out of the stylesheet' => ['#fff;}body{display:none'],
            'a list' => [['#c0392b']],
        ];
    }

    #[DataProvider('notColors')]
    public function test_something_that_is_not_a_hex_color_is_refused_and_nothing_changes(mixed $accent): void
    {
        $this->branding()->saveAccent('#2b6644');

        $this->post('/settings/branding/accent', ['accent' => $accent])->assertSessionHasErrors('accent');

        $this->assertSame('#2b6644', $this->branding()->accent());
    }

    public function test_a_color_that_is_too_light_to_read_is_refused_with_the_closest_one_that_works(): void
    {
        $this->branding()->saveAccent('#2b6644');

        $closest = ThemeDeriver::derive('#fff59d')->light['accent'];

        $response = $this->post('/settings/branding/accent', ['accent' => '#fff59d']);

        $response->assertRedirect(route('branding.edit'));
        $response->assertSessionHasErrors(['accent' => 'This color does not have enough contrast to be read as links and buttons on a light page. The closest color that does is '.$closest.'. Use it, or choose a darker color.']);
        $this->assertSame('#2b6644', $this->branding()->accent(), 'the earlier accent is kept');
    }

    public function test_the_refusal_is_shown_on_the_page_with_what_was_typed(): void
    {
        $response = $this->followingRedirects()
            ->from('/settings/branding')
            ->post('/settings/branding/accent', ['accent' => '#ffffff']);

        $response->assertOk()
            ->assertSee('does not have enough contrast')
            ->assertSee('id="accent" name="accent" value="#ffffff"', false)
            ->assertSee('aria-invalid="true"', false);

        $this->assertStrictMarkup($response->getContent(), 'branding page after a refused accent');
    }

    public function test_the_accepted_accent_is_never_changed_by_the_custom_theme_in_light_mode(): void
    {
        foreach (['#1d5fbf', '#c0392b', '#2b6644', '#036'] as $accent) {
            $this->post('/settings/branding/accent', ['accent' => $accent])->assertSessionHasNoErrors();

            $saved = (string) $this->branding()->accent();

            $this->assertSame($saved, ThemeDeriver::derive($saved)->light['accent'], $accent);
        }
    }

    // Markup

    public function test_the_page_has_no_inline_code_in_any_state(): void
    {
        $this->assertStrictMarkup($this->get('/settings/branding')->assertOk()->getContent(), 'branding page');

        $this->settings()->write($this->serverSettings());
        $this->branding()->saveAccent('#2b6644');

        if (LogoImage::isAvailable()) {
            $this->branding()->saveLogo($this->pngImage());
        }

        $html = $this->get('/settings/branding')->assertOk()->getContent();

        $this->assertStrictMarkup($html, 'branding page with everything set');

        if (LogoImage::isAvailable()) {
            $this->assertStringContainsString('src="'.route('branding.logo', ['v' => $this->branding()->logoVersion()], absolute: false).'"', $html);
        }
    }

    public function test_the_page_has_labels_and_helps_for_the_fields(): void
    {
        $html = $this->get('/settings/branding')->assertOk()->getContent();

        foreach (['field-name', 'field-address', 'field-logo', 'accent'] as $id) {
            $this->assertMatchesRegularExpression('~<label for="'.$id.'"~', $html, $id);
            $this->assertStringContainsString('id="'.$id.'"', $html);
        }

        $this->assertStringContainsString('accept="image/png,image/jpeg,image/webp"', $html);
    }

    public function test_the_text_is_plain_sentence_case(): void
    {
        $html = $this->get('/settings/branding')->assertOk()->getContent();

        foreach (['Save business details', 'Upload logo', 'Save accent color', 'Choose a picture'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
    }
}
