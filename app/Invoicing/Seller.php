<?php

namespace App\Invoicing;

use Anvil\Platform\SettingsStore;
use App\Models\CreditNote;
use App\Models\Estimate;
use App\Models\Invoice;
use Throwable;

/**
 * The business as its documents name it: the name and address from setup and
 * the phone and email, if there are any (settings.json, Settings › Branding),
 * or the product's name when none is saved. An issued document keeps its own
 * copy of all four, so a later change shows only on documents issued after it.
 */
final class Seller
{
    /** The longest name an invoice keeps (invoices.seller_name). */
    public const NAME_LIMIT = 150;

    /** @return array{name: string, address: string|null, phone: string|null, email: string|null} */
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
            'phone' => $business['phone'] ?? null,
            'email' => $business['email'] ?? null,
        ];
    }

    /**
     * The copy an invoice, a credit note or an estimate keeps, by its columns, as things stand now.
     *
     * @return array{seller_name: string, seller_address: string|null, seller_phone: string|null, seller_email: string|null}
     */
    public static function copies(): array
    {
        $seller = self::now();

        return ['seller_name' => $seller['name'], 'seller_address' => $seller['address'], 'seller_phone' => $seller['phone'], 'seller_email' => $seller['email']];
    }

    /**
     * The business as an issued document names it: from its own copy, never today's.
     *
     * @return array{name: string, address: string|null, phone: string|null, email: string|null}
     */
    public static function keptBy(Invoice|CreditNote|Estimate $document): array
    {
        return ['name' => $document->seller_name, 'address' => $document->seller_address, 'phone' => $document->seller_phone, 'email' => $document->seller_email];
    }
}
