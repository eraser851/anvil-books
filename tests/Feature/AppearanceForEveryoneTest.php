<?php

namespace Tests\Feature;

use Anvil\Platform\AppearanceFile;
use Anvil\Ui\CustomTheme;
use Anvil\Ui\EveryoneLook;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * The look for everyone (plan R4, BM7, BM8): the owner sets the theme, mode and
 * fonts for the sign-in and setup pages and for anyone who has not chosen, kept in
 * appearance.json in the data folder. Its precedence is the app's setting, then
 * the environment, then product.json; a person's own choices still win in their browser.
 */
class AppearanceForEveryoneTest extends TestCase
{
    use AssertsStrictMarkup;
    use RunsOnEngines;

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([[1, 'Olive Owner', 'olive@example.test'], [2, 'Sam Second', 'sam2@example.test']] as [$id, $name, $email]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make('A long enough password')]);
        }

        $this->owner = User::query()->findOrFail(1);
        $this->other = User::query()->findOrFail(2);

        $this->actingAs($this->owner);
    }

    private function file(): AppearanceFile
    {
        return app(AppearanceFile::class);
    }

    /** @param  array<string, string>  $fields */
    private function saveForEveryone(array $fields)
    {
        return $this->post('/settings/appearance/everyone', $fields + [
            'everyone_palette' => 'fern',
            'everyone_theme' => 'dark',
            'everyone_font_heading' => 'montserrat',
            'everyone_font_body' => 'atkinson',
        ]);
    }

    public function test_the_owner_sees_the_section_with_its_own_save_button(): void
    {
        $html = $this->get('/settings/appearance')->assertOk()->getContent();

        $this->assertStringContainsString('<h2 id="everyone-title">The look for everyone</h2>', $html);
        $this->assertStringContainsString('<span class="pill">Owner only</span>', $html);
        $this->assertStringContainsString('<button type="submit" class="button secondary">Save for everyone</button>', $html);
        $this->assertStringContainsString('<strong>Now:</strong> Harbor, follow the device, the theme&#039;s own heading font, Inter for body text.', $html);
        $this->assertStringContainsString('<option value="harbor" selected>Harbor (Anvil Books&#039; default)</option>', $html);
        $this->assertSame(1, preg_match_all('/<button[^>]*class="button primary"/', $html), 'One primary button: Save appearance.');
        $this->assertStrictMarkup($html, 'appearance, owner');
    }

    public function test_saving_for_everyone_writes_appearance_json_in_the_data_folder(): void
    {
        $this->saveForEveryone([])->assertRedirect(route('appearance.edit').'#everyone-title')->assertSessionHas('status', 'Saved for everyone.');

        $this->assertSame(['palette' => 'fern', 'theme' => 'dark', 'font_heading' => 'montserrat', 'font_body' => 'atkinson'], $this->file()->read());
        $this->assertFileExists($this->dataDirectory().DIRECTORY_SEPARATOR.'appearance.json');
    }

    public function test_someone_who_has_not_chosen_sees_the_look_for_everyone(): void
    {
        $this->file()->save(['palette' => 'fern', 'theme' => 'dark', 'font_heading' => 'montserrat', 'font_body' => 'atkinson']);

        $attributes = $this->htmlAttributes($this->get('/')->getContent());

        $this->assertSame(['fern', 'dark', 'dark', 'montserrat', 'atkinson'], [$attributes['data-palette'], $attributes['data-theme'], $attributes['data-theme-mode'], $attributes['data-font-heading'], $attributes['data-font-body']]);
    }

    public function test_the_sign_in_page_uses_the_look_for_everyone(): void
    {
        $this->file()->save(['palette' => 'clay', 'theme' => 'light', 'font_heading' => 'theme', 'font_body' => 'inter']);
        auth()->logout();

        $this->assertSame('clay', $this->htmlAttributes($this->get('/login')->assertOk()->getContent())['data-palette']);
    }

    public function test_a_persons_own_choices_still_win_in_their_browser(): void
    {
        $this->file()->save(['palette' => 'fern', 'theme' => 'dark', 'font_heading' => 'montserrat', 'font_body' => 'atkinson']);

        $attributes = $this->htmlAttributes($this->withUnencryptedCookies(['anvil_palette' => 'volt', 'anvil_theme' => 'light'])->get('/')->getContent());

        $this->assertSame(['volt', 'light', 'montserrat'], [$attributes['data-palette'], $attributes['data-theme'], $attributes['data-font-heading']]);
    }

    public function test_the_setting_wins_over_the_environment_which_wins_over_the_product(): void
    {
        config(['anvil.palette' => 'glacier', 'anvil.theme' => 'dark']);

        $this->assertSame(['glacier', 'dark'], [EveryoneLook::current()->palette, EveryoneLook::current()->mode]);

        $this->file()->save(['palette' => 'orchid', 'theme' => 'light', 'font_heading' => 'theme', 'font_body' => 'inter']);

        $this->assertSame(['orchid', 'light'], [EveryoneLook::current()->palette, EveryoneLook::current()->mode]);
    }

    public function test_custom_for_everyone_is_a_copy_of_the_owners_custom_colors_when_saved(): void
    {
        $mine = CustomTheme::make('#c2185b', null, 'neutral', 'montserrat', 'soft');

        $this->withCookie('anvil_custom', $mine->toJson())->saveForEveryone(['everyone_palette' => 'custom'])->assertRedirect();

        $this->assertSame($mine->toArray(), $this->file()->read()['custom']);

        // Someone else, who has not chosen, gets the owner's Custom colors from the install's own stylesheet.
        $this->actingAs($this->other);
        $html = $this->get('/')->getContent();

        $this->assertSame('custom', $this->htmlAttributes($html)['data-palette']);
        $this->assertStringContainsString('href="'.route('appearance.everyone', ['v' => $mine->hash()]).'" data-custom-theme', $html);

        $css = $this->get(route('appearance.everyone', ['v' => $mine->hash()], absolute: false))->assertOk();
        $this->assertStringContainsString('--accent: #c2185b;', $css->getContent());
        $this->assertSame('immutable, max-age=31536000, public', $css->headers->get('Cache-Control'));
    }

    public function test_someone_who_is_not_the_owner_cannot_save_it_and_sees_one_line(): void
    {
        $this->actingAs($this->other);

        $this->saveForEveryone([])->assertForbidden();
        $this->assertSame([], $this->file()->read());

        $html = $this->get('/settings/appearance')->assertOk()->getContent();

        $this->assertStringNotContainsString('Save for everyone', $html);
        $this->assertStringContainsString('<strong>Set for this install:</strong> Harbor, follow the device', $html);
        $this->assertStringContainsString('You are using it in this browser.', $html);

        $html = $this->withUnencryptedCookies(['anvil_palette' => 'fern'])->get('/settings/appearance')->getContent();
        $this->assertStringContainsString('<button type="submit" class="link-button" form="use-everyone-form">Use the look for everyone instead</button>', $html);
        $this->assertStringNotContainsString('href="'.route('appearance.use-everyone').'"', $html, 'a link must not change anything');
    }

    public function test_use_the_look_for_everyone_is_a_form_that_posts_with_the_token_never_a_link(): void
    {
        $html = $this->withUnencryptedCookies(['anvil_palette' => 'fern'])->get('/settings/appearance')->assertOk()->getContent();
        $xpath = new \DOMXPath($this->loadHtml($html));

        $form = $xpath->query('//form[@id="use-everyone-form"]');
        $this->assertSame(1, $form->length);
        $this->assertSame('post', strtolower($form->item(0)->getAttribute('method')));
        $this->assertSame(route('appearance.use-everyone'), $form->item(0)->getAttribute('action'));
        $this->assertSame(1, $xpath->query('.//input[@type="hidden"][@name="_token"]', $form->item(0))->length);

        // Both places that offer it are buttons of that form; no address on the page does it.
        $this->assertGreaterThanOrEqual(1, $xpath->query('//button[@type="submit"][@form="use-everyone-form"]')->length);
        $this->assertSame(0, $xpath->query('//a[contains(@href, "use-everyone")]')->length);
        $this->assertSame(0, $xpath->query('//form[@data-appearance-form]//form')->length, 'a form inside the appearance form');
    }

    public function test_opening_the_address_changes_nothing(): void
    {
        $response = $this->withUnencryptedCookies(['anvil_palette' => 'fern', 'anvil_theme' => 'dark'])->get('/settings/appearance/use-everyone');

        // No page answers a GET there (an address that matches no page is "not found" in this app).
        $response->assertNotFound();
        $this->assertSame([], array_filter($response->headers->getCookies(), static fn ($cookie): bool => str_starts_with($cookie->getName(), 'anvil_')), 'a GET cleared a cookie');
    }

    public function test_use_the_look_for_everyone_forgets_the_persons_own_choices_but_keeps_their_custom_colors(): void
    {
        $response = $this->withUnencryptedCookies(['anvil_palette' => 'fern', 'anvil_theme' => 'dark'])->post('/settings/appearance/use-everyone');

        $response->assertRedirect(route('appearance.edit'));

        foreach (['anvil_theme', 'anvil_palette', 'anvil_font_heading', 'anvil_font_body'] as $name) {
            $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === $name);
            $this->assertNotNull($cookie, $name);
            $this->assertTrue($cookie->isCleared(), "{$name} is cleared");
        }

        $this->assertNull(collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === 'anvil_custom'));
    }

    public function test_a_choice_that_is_not_listed_is_refused_and_tied_to_its_field(): void
    {
        $this->from('/settings/appearance')->saveForEveryone(['everyone_palette' => 'neon'])->assertRedirect('/settings/appearance');

        $this->assertSame([], $this->file()->read());

        $html = $this->get('/settings/appearance')->getContent();

        $this->assertStringContainsString('<a href="#everyone-palette">Choose one of the listed themes for everyone.</a>', $html);
        $this->assertMatchesRegularExpression('/<select id="everyone-palette" name="everyone_palette" aria-describedby="everyone-palette-help everyone-palette-error"\s+aria-invalid="true"\s*>/', $html);
        $this->assertStringContainsString('<p class="error" id="everyone-palette-error">', $html);
    }

    public function test_a_damaged_file_reads_as_nothing_and_unknown_fields_are_dropped(): void
    {
        file_put_contents($this->file()->path(), '{"palette": "terminal", "theme": "purple", "font_body": "inter", "extra": "x"}');

        $this->assertSame(['palette' => 'terminal', 'font_body' => 'inter'], $this->file()->read());

        file_put_contents($this->file()->path(), 'not json');
        $this->assertSame([], $this->file()->read());

        file_put_contents($this->file()->path(), '{"palette": "custom"}');
        $this->assertSame([], $this->file()->read(), 'Custom without its colors is not a look.');
    }

    public function test_an_owner_may_choose_a_dark_only_preset_for_everyone(): void
    {
        $this->saveForEveryone(['everyone_palette' => 'terminal', 'everyone_theme' => 'system'])->assertRedirect();

        $attributes = $this->htmlAttributes($this->get('/')->getContent());

        $this->assertSame(['terminal', 'dark', 'system', 'dark'], [$attributes['data-palette'], $attributes['data-theme'], $attributes['data-theme-mode'], $attributes['data-mode-locked']]);
    }
}
