<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\MakesBackups;
use Tests\TestCase;

/**
 * What only the person who runs a server needs (commands, settings in the
 * environment) is in one closed fold on its page, "On a server", so that
 * everyone else need not read past it. Updates is the desktop app's page, and
 * its fold holds the launcher's commands: "From a command line". It opens without JavaScript, and a
 * printed page shows it open.
 */
class ServerHelpTest extends TestCase
{
    use AssertsStrictMarkup;
    use MakesBackups;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('users')->insert(['id' => 1, 'name' => 'Olive Owner', 'email' => 'olive@example.test', 'password' => Hash::make('A long enough password')]);
        $this->actingAs(User::query()->findOrFail(1));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function pages(): array
    {
        return [
            'Appearance' => ['/settings/appearance', ['appearance.json', 'ANVIL_PALETTE', 'ANVIL_THEME']],
            'Export' => ['/settings/export', ['php artisan anvil:export', 'php artisan anvil:import']],
            'Backups' => ['/settings/backups', [
                'php artisan schedule:run', 'ANVIL_BACKUP_SCHEDULE', 'ANVIL_BACKUP_CATCH_UP', 'ANVIL_BACKUP_PASSPHRASE', 'php artisan anvil:backup',
                'php artisan migrate', 'php artisan anvil:backup:verify', 'php artisan anvil:backup:restore', '--key-file=', '--passphrase-file=',
            ]],
            'Updates' => ['/settings/updates', ['launcher.ps1 -Update', 'anvil-books-run --update', 'anvil:update FILE --check']],
            'About' => ['/settings/about', ['php artisan anvil:ledger:check', 'php artisan anvil:documents:check']],
        ];
    }

    /** @param list<string> $words */
    #[DataProvider('pages')]
    public function test_the_server_words_are_in_one_closed_fold_and_nowhere_else(string $address, array $words): void
    {
        $this->assertFolded($address, $words);
    }

    public function test_a_passphrase_set_in_the_environment_names_its_setting_in_the_fold_only(): void
    {
        $this->usePassphrase();

        $outside = $this->assertFolded('/settings/backups', ['The key in use: the passphrase in the setting ANVIL_BACKUP_PASSPHRASE.']);
        $this->assertStringContainsString('It is set in the environment (see "On a server" below).', $outside);
    }

    public function test_the_fold_is_printed_open(): void
    {
        $css = (string) file_get_contents(base_path('packages/ui/resources/css/print.css'));

        $this->assertMatchesRegularExpression('/details\.server-help::details-content\s*\{[^}]*content-visibility:\s*visible;/', $css);
    }

    /** @param list<string> $words */
    private function assertFolded(string $address, array $words): string
    {
        $html = (string) $this->get($address)->assertOk()->getContent();
        $folds = $this->loadHtml($html);
        $xpath = new \DOMXPath($folds);
        $found = $xpath->query('//main//details[contains(@class, "server-help")]');

        $this->assertSame(1, $found->length, "{$address}: not one fold");
        $fold = $found->item(0);
        $this->assertFalse($fold->hasAttribute('open'), "{$address}: the fold starts open");
        $this->assertSame($address === '/settings/updates' ? 'From a command line' : 'On a server', trim($xpath->query('./summary', $fold)->item(0)->textContent));

        $inside = $this->oneLine($fold->textContent);
        $fold->parentNode->removeChild($fold);
        $outside = $this->oneLine($xpath->query('//main')->item(0)->textContent);

        foreach ($words as $word) {
            $this->assertStringContainsString($word, $inside, "{$address}: the fold does not say it");
            $this->assertStringNotContainsString($word, $outside, "{$address}: said outside the fold");
        }

        $this->assertStringNotContainsString('php artisan', $outside, $address);
        $this->assertStringNotContainsString('ANVIL_', $outside, $address);

        return $outside;
    }

    private function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }
}
