<?php

namespace Tests\Feature\Transfer;

use Anvil\Platform\Transfer\ExportArchive;
use Illuminate\Support\ViewErrorBag;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Concerns\ActsAsTheOwner;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * Settings > Export: the page and the download.
 */
class ExportPageTest extends TestCase
{
    use ActsAsTheOwner;
    use AssertsStrictMarkup;
    use MovesAnInstall;
    use RunsOnEngines;

    private function exportsFolder(): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.'exports';
    }

    // The page ----------------------------------------------------------------

    public function test_the_page_says_what_the_file_holds_and_warns_about_the_password_hashes(): void
    {
        $response = $this->get('/settings/export')
            ->assertOk()
            ->assertSee('Download an export')
            ->assertSee('password hashes')
            ->assertSee('Keep it like a backup')
            ->assertSee('all of your business data')
            ->assertSee('does not hold the database settings or the database password')
            ->assertSee('php artisan anvil:export')
            ->assertSee('php artisan anvil:import')
            ->assertSee('same version');

        $this->assertStrictMarkup($response->getContent(), 'export page');
    }

    public function test_the_download_is_a_form_post_with_a_csrf_token(): void
    {
        $html = $this->get('/settings/export')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<form method="post" action="'.preg_quote(route('export.download'), '~').'"[^>]*>\s*<input type="hidden" name="_token"~', $html);
        $this->assertMatchesRegularExpression('~<button type="submit" class="button primary"\s*>Download an export</button>~', $html);
    }

    public function test_the_page_is_in_the_sidebar_and_marked_as_the_current_page(): void
    {
        $html = $this->get('/settings/export')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(route('export.show'), '~').'"\s+aria-current="page"\s*>Export</a>~', $html);

        $other = $this->get('/settings/branding')->assertOk()->getContent();

        $this->assertStringContainsString('href="'.route('export.show').'"', $other);
        $this->assertDoesNotMatchRegularExpression('~href="'.preg_quote(route('export.show'), '~').'"\s+aria-current~', $other);
    }

    public function test_it_needs_a_signed_in_person(): void
    {
        auth()->logout();

        $this->get('/settings/export')->assertRedirect(route('login'));
        $this->post('/settings/export')->assertRedirect(route('login'));

        $this->assertDirectoryDoesNotExist($this->exportsFolder(), 'a signed-out visitor made an export');
    }

    public function test_the_page_says_so_and_turns_the_button_off_when_php_has_no_zip_support(): void
    {
        // The page is given "available" by the controller; here it is told that PHP has no zip extension.
        $html = view('anvil-platform::settings.export', ['available' => false, 'errors' => new ViewErrorBag])->render();

        $this->assertStringContainsString('Exports cannot be made here', $html);
        $this->assertStringContainsString('the zip extension', $html);
        $this->assertMatchesRegularExpression('~<button type="submit" class="button primary" disabled\s*>Download an export</button>~', $html);
        $this->assertStrictMarkup($html, 'export page without zip support');
    }

    // The download ------------------------------------------------------------

    public function test_the_download_is_a_zip_that_is_a_good_export(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();

        $response = $this->post('/settings/export')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/zip')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertMatchesRegularExpression('/^attachment; filename=anvil-books-export-\d{8}-\d{6}\.zip$/', (string) $response->headers->get('Content-Disposition'));
        $cache = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);
        $this->assertStringNotContainsString('public', $cache);

        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $file = $response->baseResponse->getFile()->getPathname();

        // Made in the data folder, never in public/.
        $this->assertStringStartsWith($this->exportsFolder().DIRECTORY_SEPARATOR, $file);
        $this->assertStringStartsNotWith(realpath(public_path()), (string) realpath($file));

        // Sent, then deleted: nothing that holds password hashes is left lying around.
        $property = new ReflectionProperty(BinaryFileResponse::class, 'deleteFileAfterSend');
        $this->assertTrue($property->getValue($response->baseResponse));

        ob_start();
        $response->baseResponse->sendContent();
        $bytes = (string) ob_get_clean();

        $this->assertFileDoesNotExist($file);
        $this->assertSame([], array_values(array_diff(scandir($this->exportsFolder()) ?: [], ['.', '..'])));

        // What was sent is a whole export.
        $path = $this->scratch().DIRECTORY_SEPARATOR.'downloaded.zip';
        file_put_contents($path, $bytes);

        $archive = ExportArchive::open($path);
        $this->assertSame(['users', 'zz_test_accounts', 'aa_test_entries'], $this->filledTablesOnly($archive->manifest()->tableNames()));
        $this->assertSame(17, array_sum(array_column($archive->manifest()->tables, 'rows')));
        $this->assertStringNotContainsString(self::SOURCE_DATABASE_PASSWORD, (string) $archive->dataFile('data/settings.json'));
        $archive->close();
    }

    public function test_a_download_changes_nothing(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();

        $before = $this->snapshot();
        $settings = (string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json');

        $this->post('/settings/export')->assertOk();

        $this->assertSame($before, $this->snapshot());
        $this->assertSame($settings, file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json'));
    }

    public function test_an_export_that_cannot_be_made_sends_the_person_back_with_the_reason(): void
    {
        file_put_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json', '{ damaged');

        $response = $this->followingRedirects()->from('/settings/export')->post('/settings/export');

        $response->assertOk()
            ->assertSee('The export could not be made')
            ->assertSee('settings file in the data folder could not be read');

        $this->assertStrictMarkup($response->getContent(), 'export page with an error');
        $this->assertSame([], array_values(array_diff(scandir($this->exportsFolder()) ?: [], ['.', '..'])), 'a failed export left a file');
    }

    public function test_downloads_are_limited_to_a_few_a_minute(): void
    {
        foreach (range(1, 6) as $attempt) {
            $this->post('/settings/export')->assertOk();
        }

        $this->post('/settings/export')->assertStatus(429);
    }

    public function test_the_limit_is_for_the_downloads_not_for_looking_at_the_page(): void
    {
        foreach (range(1, 6) as $attempt) {
            $this->post('/settings/export')->assertOk();
        }

        $this->get('/settings/export')->assertOk();
    }
}
