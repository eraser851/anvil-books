<?php

namespace Anvil\Platform\Install;

use Anvil\Core\Product;
use Anvil\Platform\SettingsStore;

/**
 * The platform's own setup step: the name, and an address if the person wants to
 * give one, of the business or household the install is for. The words come from
 * the product ("organization": business in Books, household in Keep). Its page is
 * /install/business, and it is saved as "business" in settings.json, which
 * Settings > Branding changes later and the home page shows. The same page asks
 * for the install's time zone, which is a field of its own in settings.json
 * ("timezone"; see FinishInstall and Anvil\Core\Clock), not part of "business".
 */
final class OrganizationStep implements SetupStep
{
    public function name(): string
    {
        return 'business';
    }

    public function welcomePhrase(): string
    {
        return 'name your '.Product::word('organization');
    }

    public function settingsKey(): string
    {
        return 'business';
    }

    public function settingsValue(array $answers): mixed
    {
        return ['name' => $answers['name'], 'address' => $answers['address'] ?? null];
    }

    public function checkSetting(mixed $value): mixed
    {
        return (new SettingsStore)->checkBusiness($value);
    }

    public function reviewView(): string
    {
        return 'anvil-platform::install.review.business';
    }

    public function finishingNote(): ?string
    {
        return null;
    }
}
