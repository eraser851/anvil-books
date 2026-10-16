<?php

namespace Anvil\Core;

/**
 * The product this application is running as, read from config/anvil.php.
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
}
