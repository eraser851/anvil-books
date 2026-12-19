<?php

namespace App\Install;

use Anvil\Core\Currency;
use Anvil\Platform\Install\SetupStep;
use InvalidArgumentException;

/**
 * Anvil Books' setup step: the one currency the whole ledger is kept in (plan
 * decision F6). It is kept as "currency" in settings.json, as its three-letter
 * code, and Anvil\Core\Currency reads it from there (AppServiceProvider). It is
 * chosen here only: Settings > General shows it and never changes it, and the
 * books never convert between currencies. An install set up before this step
 * existed has no "currency" field and is read as US dollars.
 *
 * Its page and form are App\Http\Controllers\Install\CurrencyController.
 */
final class CurrencyStep implements SetupStep
{
    /** The currencies offered, in the order the mockup lists them: code => name. */
    public const CHOICES = [
        'USD' => 'US dollar',
        'CAD' => 'Canadian dollar',
        'EUR' => 'Euro',
        'GBP' => 'British pound',
        'AUD' => 'Australian dollar',
        'NZD' => 'New Zealand dollar',
        'MXN' => 'Mexican peso',
        'INR' => 'Indian rupee',
        'JPY' => 'Japanese yen',
    ];

    /** How a currency is named on the page: "US dollar (USD, $)". A code not offered is shown as itself. */
    public static function label(string $code): string
    {
        if (! isset(self::CHOICES[$code])) {
            return $code;
        }

        return self::CHOICES[$code].' ('.$code.', '.Currency::of($code)->symbol.')';
    }

    public function name(): string
    {
        return 'currency';
    }

    public function welcomePhrase(): string
    {
        return 'say which currency your books are in';
    }

    public function settingsKey(): string
    {
        return 'currency';
    }

    public function settingsValue(array $answers): mixed
    {
        return $answers['currency'];
    }

    public function checkSetting(mixed $value): mixed
    {
        if (! is_string($value) || ! array_key_exists($value, self::CHOICES)) {
            throw new InvalidArgumentException('The setting "currency" must be one of: '.implode(', ', array_keys(self::CHOICES)).'.');
        }

        return $value;
    }

    public function reviewView(): string
    {
        return 'install.review.currency';
    }

    public function finishingNote(): ?string
    {
        return null;
    }
}
