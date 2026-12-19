<?php

namespace App\Invoicing;

use Anvil\Platform\SettingsStore;
use Throwable;

/**
 * The business as an invoice names it: the name and address from setup
 * (settings.json, Settings › Branding), or the product's name when none is
 * saved. An issued invoice keeps its own copy, so a later change shows only
 * on documents issued after it.
 */
final class Seller
{
    /** The longest name an invoice keeps (invoices.seller_name). */
    public const NAME_LIMIT = 150;

    /** @return array{name: string, address: string|null} */
    public static function now(): array
    {
        try {
            $business = (new SettingsStore)->business();
        } catch (Throwable) {
            $business = null;
        }

        $name = trim((string) ($business['name'] ?? ''));
        $address = trim((string) ($business['address'] ?? ''));

        return [
            'name' => mb_substr($name !== '' ? $name : (string) config('anvil.name'), 0, self::NAME_LIMIT),
            'address' => $address === '' ? null : $address,
        ];
    }
}
