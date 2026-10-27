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
        $this->assertSame(['chart' => ['chart' => 'template']], $product->trialSetup, 'The desktop trial answers the chart step.');
        $this->assertSame('harbor', $product->palette);

        $this->assertSame('books', Product::key());
        $this->assertSame('anvil-books', Product::id());
        $this->assertSame('Anvil Books', Product::name());
        $this->assertSame('books', Product::word('data'));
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
