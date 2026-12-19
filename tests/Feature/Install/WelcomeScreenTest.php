<?php

namespace Tests\Feature\Install;

use Anvil\Platform\SetupCode;
use DOMXPath;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * The wizard's first screen. The code field comes first, in plain words; where
 * the code is kept, the folder's setting and the command are folded under
 * "Installing on a server?". The desktop app, which opens setup by itself, shows
 * no code field and none of the server words.
 */
class WelcomeScreenTest extends TestCase
{
    use AssertsStrictMarkup;
    use StartsUninstalled;

    private function unlock(): void
    {
        $this->post(route('install.unlock'), ['code' => app(SetupCode::class)->current()])->assertRedirect(route('install.database'));
    }

    /** The page as the desktop app runs it: the launcher names the program folder. */
    private function asTheDesktopApp(): void
    {
        config(['anvil.update.install_dir' => $this->dataDirectory().DIRECTORY_SEPARATOR.'program']);
    }

    public function test_on_a_server_the_code_field_comes_before_the_server_help_which_is_folded(): void
    {
        config(['anvil.database_from_environment' => false]);

        $html = $this->get('/install')->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));

        $this->assertStringContainsString('Setup takes a few minutes. You will choose a database, create your account, name your business, say which currency your books are in, set when your fiscal year starts and pick how to start your chart of accounts.', preg_replace('/\s+/', ' ', $html));

        $help = $xpath->query('//main//form//details[@class="disclosure"]');
        $this->assertSame(1, $help->length, 'the server help is not in a disclosure');
        $this->assertFalse($help->item(0)->hasAttribute('open'), 'the server help starts closed');
        $this->assertSame('Installing on a server?', trim($xpath->query('./summary', $help->item(0))->item(0)->textContent));

        // Everything a server's administrator needs is inside it, and nowhere else on the page.
        $folded = $help->item(0)->textContent;
        $this->assertStringContainsString('setup-code.txt', $folded);
        $this->assertStringContainsString('ANVIL_DATA_DIR', $folded);
        $this->assertStringContainsString('php artisan anvil:setup-code', $folded);

        $outside = $xpath->query('//main')->item(0)->textContent;
        $outside = str_replace($folded, '', $outside);
        $this->assertStringNotContainsString('ANVIL_DATA_DIR', $outside);
        $this->assertStringNotContainsString('php artisan', $outside);
        $this->assertStringNotContainsString('setup-code.txt', $outside);
        $this->assertStringNotContainsString('desktop app', $outside);

        // The field, then the help, then the button.
        $field = strpos($html, 'name="code"');
        $details = strpos($html, '<details');
        $button = strpos($html, '>Continue</button>');
        $this->assertTrue($field !== false && $details !== false && $button !== false);
        $this->assertLessThan($details, $field, 'the code field does not come first');
        $this->assertLessThan($button, $details);

        $this->assertStrictMarkup($html, 'the welcome page on a server');
    }

    public function test_a_server_whose_database_is_named_by_its_environment_does_not_promise_a_choice(): void
    {
        config(['anvil.database_from_environment' => true]);

        $this->get('/install')->assertOk()->assertSee('You will see where your data is kept, create your account, name your business, say which currency your books are in, set when your fiscal year starts and pick how to start your chart of accounts.');
    }

    public function test_a_server_page_never_shows_where_the_data_folder_is(): void
    {
        $this->get('/install')->assertOk()->assertDontSee($this->dataDirectory());
    }

    public function test_the_desktop_app_shows_no_code_field_and_no_server_words(): void
    {
        $this->asTheDesktopApp();
        $this->unlock();

        $html = $this->get('/install')->assertOk()->getContent();
        $text = preg_replace('/\s+/', ' ', strip_tags($html));

        $this->assertStringContainsString('Setup takes a few minutes. You will create your account, name your business, say which currency your books are in, set when your fiscal year starts and pick how to start your chart of accounts.', $text);
        $this->assertStringContainsString('Everything stays on this computer. Nothing is sent anywhere.', $text);
        $this->assertStringContainsString('>Start setup</a>', $html);

        foreach (['name="code"', 'Enter the setup code', 'ANVIL_DATA_DIR', 'php artisan', 'setup-code.txt', 'Installing on a server?', 'choose a database', 'where your data is kept', '<details'] as $word) {
            $this->assertStringNotContainsString($word, $html, "the desktop welcome page says \"{$word}\"");
        }

        $this->assertStrictMarkup($html, 'the welcome page in the desktop app');
    }

    public function test_a_server_after_the_code_does_not_say_everything_stays_on_this_computer(): void
    {
        $this->unlock();

        $this->get('/install')->assertOk()->assertSee('Start setup')->assertDontSee('Everything stays on this computer');
    }

    public function test_a_desktop_app_that_could_not_open_setup_by_itself_shows_the_code_screen_with_the_files_full_path(): void
    {
        $this->asTheDesktopApp();

        // From this computer, as the desktop app's window is.
        $html = $this->get('/install')->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));

        $this->assertSame(1, $xpath->query('//main//input[@name="code"]')->length);

        $folded = $xpath->query('//main//details[@class="disclosure"]')->item(0)->textContent;
        $this->assertStringContainsString($this->dataDirectory().DIRECTORY_SEPARATOR.'setup-code.txt', $folded);

        // From another computer, the same install never shows the path.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get('/install')->assertOk()->assertDontSee($this->dataDirectory());
    }
}
