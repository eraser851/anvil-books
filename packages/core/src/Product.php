<?php

namespace Anvil\Core;

/**
 * The product this application is running as, read from config/anvil.php,
 * which takes it from the application's product.json (see ProductDefinition).
 */
final class Product
{
    /** The display name, for example "Anvil Books". */
    public static function name(): string
    {
        return (string) config('anvil.name');
    }

    /** The product key, for example "books". */
    public static function key(): string
    {
        return (string) config('anvil.product');
    }

    /** The id in file and folder names, for example "anvil-books". */
    public static function id(): string
    {
        return (string) config('anvil.id');
    }

    /** The version this copy is (from RELEASE.json), or null when it does not know (a checkout). */
    public static function version(): ?string
    {
        $version = config('anvil.version');

        return is_string($version) && $version !== '' ? $version : null;
    }

    /**
     * One of the product's words (see ProductDefinition::WORDS), for example
     * "books" for "data" and "business" for "organization".
     */
    public static function word(string $name): string
    {
        return (string) config('anvil.words.'.$name);
    }

    /** The same word with a capital first letter, for the start of a heading or a sentence. */
    public static function capitalized(string $name): string
    {
        return ucfirst(self::word($name));
    }

    /**
     * The documents this product prints the business's details on, as the words after
     * "on" ("invoices, and on statements"), or null when it prints none. Only a product
     * that prints documents has a phone and an email among its details (Settings ›
     * Branding, settings.json).
     */
    public static function printedOn(): ?string
    {
        $words = config('anvil.documents.printed_on');

        return is_string($words) && $words !== '' ? $words : null;
    }

    /**
     * Tables of the product's own that exports and backups leave out, each with the reason.
     *
     * @return array<string, string>
     */
    public static function excludedTables(): array
    {
        $tables = config('anvil.transfer.excluded_tables', []);

        return is_array($tables) ? $tables : [];
    }
}
