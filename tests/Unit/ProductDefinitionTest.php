<?php

namespace Tests\Unit;

use Anvil\Core\Product;
use Anvil\Core\ProductDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * product.json: what this application is, for the shared packages and the desktop
 * build (see docs/shared-platform.md, "The product definition").
 */
class ProductDefinitionTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function valid(): array
    {
        return [
            'key' => 'keep',
            'name' => 'Anvil Keep',
            'id' => 'anvil-keep',
            'summary' => 'A personal finance companion.',
            'palette' => 'glacier',
            'theme' => 'system',
            'accent' => '#0A6D82',
            'desktop' => ['data_folder' => 'anvil-keep', 'port' => 48081],
            'words' => ['data' => 'records', 'organization' => 'household'],
            'transfer' => ['excluded_tables' => ['imports_scratch' => 'Work in progress, rebuilt on the next import.']],
        ];
    }

    public function test_books_product_json_is_what_the_running_app_uses(): void
    {
        $product = ProductDefinition::load(base_path('product.json'));

        $this->assertSame('books', $product->key);
        $this->assertSame('anvil-books', $product->id);
        $this->assertSame(48080, $product->port);
        $this->assertSame('anvil-books', $product->dataFolder);
        $this->assertSame(['currency' => ['currency' => 'USD'], 'fiscal-year' => ['fiscal_year_start_month' => '1'], 'chart' => ['chart' => 'template']], $product->trialSetup, 'The desktop trial answers the currency, the fiscal year and the chart, in the order setup asks them.');
        $this->assertSame('harbor', $product->palette);

        $this->assertSame('books', Product::key());
        $this->assertSame('anvil-books', Product::id());
        $this->assertSame('Anvil Books', Product::name());
        $this->assertSame('books', Product::word('data'));
        $this->assertSame('The ledger, invoicing, expenses, bills, bank import, recurring documents and estimates are built; the rest is not built yet.', Product::word('prerelease'));
        $this->assertSame('Business', Product::capitalized('organization'));
        $this->assertSame([], Product::excludedTables());
        $this->assertSame(['data_folder' => 'anvil-books', 'port' => 48080], config('anvil.desktop'));
        $this->assertSame('harbor', config('anvil.palette'));
        $this->assertSame('#1d5fbf', config('anvil.accent'));
    }

    public function test_another_product_reads_with_its_own_names_and_defaults(): void
    {
        $product = ProductDefinition::fromArray(self::valid());

        $this->assertSame('anvil-keep', $product->id);
        $this->assertSame(48081, $product->port);
        $this->assertSame('#0a6d82', $product->accent, 'The accent is kept in lower case.');
        $this->assertSame(['data' => 'records', 'organization' => 'household', 'organization_help' => '', 'prerelease' => '', 'summary_accent' => ''], $product->words, 'The optional words are empty when left out.');
        $this->assertSame(['imports_scratch' => 'Work in progress, rebuilt on the next import.'], $product->excludedTables);
        $this->assertSame([], $product->trialSetup, 'A product with no steps of its own gives the trial nothing to answer.');
        $this->assertSame(['', [], []], [$product->menuGenericName, $product->menuCategories, $product->menuKeywords], 'No menu words: the menu entry leaves those lines out.');
    }

    public function test_the_source_address_comes_from_the_product_definition(): void
    {
        $product = ProductDefinition::fromArray([...self::valid(), 'source' => [
            'url' => 'https://source.example.test/anvil/keep',
            'version_url' => 'https://source.example.test/anvil/keep/tree/v{version}',
        ]]);

        $this->assertSame('https://source.example.test/anvil/keep', $product->sourceUrl);
        $this->assertSame('https://source.example.test/anvil/keep/tree/v{version}', $product->sourceVersionUrl);

        // Left out, there is none; the address of a version may be left out by itself.
        $this->assertSame([null, null], [ProductDefinition::fromArray(self::valid())->sourceUrl, ProductDefinition::fromArray(self::valid())->sourceVersionUrl]);
        $this->assertNull(ProductDefinition::fromArray([...self::valid(), 'source' => ['url' => 'https://source.example.test/x']])->sourceVersionUrl);

        // Books names its own, and the running app has it.
        $books = ProductDefinition::load(base_path('product.json'));
        $this->assertSame(['url' => $books->sourceUrl, 'version_url' => $books->sourceVersionUrl], config('anvil.source'));
        $this->assertStringStartsWith('https://', (string) $books->sourceUrl);
        $this->assertStringStartsWith($books->sourceUrl.'/', (string) $books->sourceVersionUrl);
    }

    /** @return array<string, array{mixed}> */
    public static function wrongSources(): array
    {
        return [
            'not a section' => ['https://source.example.test/x'],
            'no address' => [['version_url' => 'https://source.example.test/x/tree/v{version}']],
            'not https' => [['url' => 'http://source.example.test/x']],
            'a script address' => [['url' => 'javascript:alert(1)']],
            'a space in it' => [['url' => 'https://source.example.test/a b']],
            'a quote in it' => [['url' => 'https://source.example.test/a"b']],
            'a version address with no version in it' => [['url' => 'https://source.example.test/x', 'version_url' => 'https://source.example.test/x/tree/main']],
            'a version address that is not https' => [['url' => 'https://source.example.test/x', 'version_url' => 'ftp://source.example.test/v{version}']],
        ];
    }

    #[DataProvider('wrongSources')]
    public function test_a_source_address_that_is_not_a_plain_https_address_is_refused(mixed $source): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('source');

        ProductDefinition::fromArray([...self::valid(), 'source' => $source]);
    }

    public function test_the_menu_entrys_words_come_from_desktop_menu(): void
    {
        $books = ProductDefinition::load(base_path('product.json'));

        $this->assertSame('Bookkeeping', $books->menuGenericName);
        $this->assertSame(['Office', 'Finance'], $books->menuCategories);
        $this->assertSame(['bookkeeping', 'invoices', 'accounting'], $books->menuKeywords);

        $data = self::valid();
        $data['desktop']['menu'] = ['generic_name' => 'Personal finance', 'categories' => ['Office', 'X-Anvil'], 'keywords' => ['budget', 'money in and out']];
        $keep = ProductDefinition::fromArray($data);

        $this->assertSame('Personal finance', $keep->menuGenericName);
        $this->assertSame(['Office', 'X-Anvil'], $keep->menuCategories);
        $this->assertSame(['budget', 'money in and out'], $keep->menuKeywords);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function wrongMenus(): array
    {
        return [
            'not a section' => ['Bookkeeping', 'desktop.menu must hold'],
            'a generic name with a semicolon' => [['generic_name' => 'Books; ledgers'], 'desktop.menu.generic_name'],
            'a generic name on two lines' => [['generic_name' => "Books\nLedgers"], 'desktop.menu.generic_name'],
            'categories as text' => [['categories' => 'Office;Finance;'], 'desktop.menu.categories must be a list'],
            'a category with a space' => [['categories' => ['Office', 'Personal Finance']], 'desktop.menu.categories must be menu category names'],
            'a keyword with a semicolon' => [['keywords' => ['budget;money']], 'desktop.menu.keywords must each be'],
            'a keyword with a backslash' => [['keywords' => ['budget\\n']], 'desktop.menu.keywords must each be'],
            'an empty keyword' => [['keywords' => [' ']], 'desktop.menu.keywords must each be'],
        ];
    }

    #[DataProvider('wrongMenus')]
    public function test_menu_words_a_desktop_entry_cannot_hold_are_refused(mixed $menu, string $message): void
    {
        $data = self::valid();
        $data['desktop']['menu'] = $menu;

        try {
            ProductDefinition::fromArray($data);
            $this->fail('A wrong desktop.menu was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    /** @return array<string, array{callable(array<string, mixed>): array<string, mixed>, string}> */
    public static function refusals(): array
    {
        return [
            'no key' => [static function (array $d): array {
                unset($d['key']);

                return $d;
            }, 'key'],
            'a key with capitals' => [static fn (array $d): array => ['key' => 'Keep'] + $d, 'key'],
            'an id with a slash' => [static fn (array $d): array => ['id' => 'anvil/keep'] + $d, 'id'],
            'a name on two lines' => [static fn (array $d): array => ['name' => "Anvil\nKeep"] + $d, 'name'],
            'a port below 1024' => [static fn (array $d): array => ['desktop' => ['data_folder' => 'anvil-keep', 'port' => 80]] + $d, 'desktop.port'],
            'a port as text' => [static fn (array $d): array => ['desktop' => ['data_folder' => 'anvil-keep', 'port' => '48081']] + $d, 'desktop.port'],
            'a data folder with a slash' => [static fn (array $d): array => ['desktop' => ['data_folder' => '../keep', 'port' => 48081]] + $d, 'desktop.data_folder'],
            'no desktop section' => [static function (array $d): array {
                unset($d['desktop']);

                return $d;
            }, 'desktop'],
            'an unknown theme' => [static fn (array $d): array => ['theme' => 'sepia'] + $d, 'theme'],
            'an accent that is not a color' => [static fn (array $d): array => ['accent' => 'teal'] + $d, 'accent'],
            'no data word' => [static fn (array $d): array => ['words' => ['organization' => 'household']] + $d, 'words.data'],
            'an empty organization word' => [static fn (array $d): array => ['words' => ['data' => 'records', 'organization' => ' ']] + $d, 'words.organization'],
            'an excluded table with no reason' => [static fn (array $d): array => ['transfer' => ['excluded_tables' => ['imports_scratch' => '']]] + $d, 'excluded_tables'],
            'an excluded table with a bad name' => [static fn (array $d): array => ['transfer' => ['excluded_tables' => ['drop table;' => 'x']]] + $d, 'excluded_tables'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_definition_that_is_wrong_is_refused_with_the_field_named(callable $change, string $field): void
    {
        try {
            ProductDefinition::fromArray($change(self::valid()));
            $this->fail('A wrong definition was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($field, $exception->getMessage());
        }
    }

    public function test_a_file_that_is_missing_or_not_json_is_refused(): void
    {
        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'product.json';

        foreach ([null, '{"key": ', '"books"'] as $contents) {
            if ($contents !== null) {
                file_put_contents($path, $contents);
            }

            try {
                ProductDefinition::load($path);
                $this->fail('A broken product.json was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('product definition', $exception->getMessage());
            }
        }
    }
}
