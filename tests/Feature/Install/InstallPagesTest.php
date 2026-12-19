<?php

namespace Tests\Feature\Install;

use Anvil\Platform\ConnectionTester;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\FakeConnectionTester;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * Every page of the wizard keeps to the strict Content Security Policy: the
 * header is sent, and the markup has no inline script or style and loads
 * nothing from another site.
 */
class InstallPagesTest extends TestCase
{
    use AssertsStrictMarkup;
    use StartsUninstalled;
    use WalksTheSetupWizard;

    private const POLICY = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'";

    private function assertCleanPage(string $route, string $label, string $heading): void
    {
        $response = $this->get(route($route));

        $response->assertOk();
        $response->assertHeader('Content-Security-Policy', self::POLICY);
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertSee($heading);

        $html = $response->getContent();

        $this->assertStrictMarkup($html, $label);
        $this->assertSame(1, substr_count($html, '<h1'), "{$label}: needs exactly one heading");
    }

    public function test_every_page_of_the_wizard_is_clean_and_has_the_policy(): void
    {
        $this->assertCleanPage('install.welcome', 'welcome', 'Welcome to');
        $this->assertCleanPage('install.database', 'database', 'Step 1 of 7');

        $this->post(route('install.database.store'), $this->sqliteAnswers());
        $this->assertCleanPage('install.owner', 'owner', 'Step 2 of 7');

        $this->post(route('install.owner.store'), $this->ownerAnswers());
        $this->assertCleanPage('install.business', 'business', 'Step 3 of 7');

        $this->post(route('install.business.store'), $this->businessAnswers());
        $this->assertCleanPage('install.currency', 'currency', 'Step 4 of 7');

        $this->post(route('install.currency.store'), $this->currencyAnswers());
        $this->assertCleanPage('install.fiscal-year', 'fiscal year', 'Step 5 of 7');

        $this->post(route('install.fiscal-year.store'), $this->fiscalYearAnswers());
        $this->assertCleanPage('install.chart', 'chart', 'Step 6 of 7');

        $this->post(route('install.chart.store'), $this->chartAnswers());
        $this->assertCleanPage('install.done', 'review', 'Step 7 of 7');
    }

    public function test_the_pages_are_clean_when_they_show_errors_and_notices(): void
    {
        $this->app->instance(ConnectionTester::class, FakeConnectionTester::failing());

        // Errors on the database step.
        $this->post(route('install.database.store'), ['driver' => 'mysql']);
        $this->assertCleanPage('install.database', 'database with errors', 'Some answers need fixing');

        // A connection test result.
        $this->post(route('install.database.test'), $this->serverAnswers());
        $this->assertCleanPage('install.database', 'database with a failed test', 'The test did not work');

        $this->app->instance(ConnectionTester::class, FakeConnectionTester::succeeding());
        $this->post(route('install.database.test'), $this->serverAnswers());
        $this->assertCleanPage('install.database', 'database with a good test', 'Connected');

        // Errors on the other steps.
        $this->post(route('install.database.store'), $this->serverAnswers());
        $this->post(route('install.owner.store'), []);
        $this->assertCleanPage('install.owner', 'owner with errors', 'Some answers need fixing');

        $this->post(route('install.owner.store'), $this->ownerAnswers());
        $this->post(route('install.business.store'), []);
        $this->assertCleanPage('install.business', 'business with errors', 'Some answers need fixing');

        $this->post(route('install.business.store'), $this->businessAnswers());
        $this->post(route('install.currency.store'), []);
        $this->assertCleanPage('install.currency', 'currency with errors', 'Some answers need fixing');

        $this->post(route('install.currency.store'), $this->currencyAnswers());
        $this->post(route('install.fiscal-year.store'), []);
        $this->assertCleanPage('install.fiscal-year', 'fiscal year with errors', 'Some answers need fixing');

        $this->post(route('install.fiscal-year.store'), $this->fiscalYearAnswers());
        $this->post(route('install.chart.store'), []);
        $this->assertCleanPage('install.chart', 'chart with errors', 'Some answers need fixing');
    }

    public function test_the_pages_follow_the_chosen_theme_like_the_rest_of_the_site(): void
    {
        $html = $this->withUnencryptedCookies(['anvil_palette' => 'volt', 'anvil_theme' => 'dark'])
            ->get(route('install.welcome'))
            ->getContent();

        $attributes = $this->htmlAttributes($html);

        $this->assertSame('volt', $attributes['data-palette']);
        $this->assertSame('dark', $attributes['data-theme']);
    }

    public function test_every_form_has_a_forgery_token_and_posts_to_this_site(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers());
        $this->post(route('install.owner.store'), $this->ownerAnswers());
        $this->post(route('install.business.store'), $this->businessAnswers());
        $this->completeCurrencyAndFiscalYear();
        $this->post(route('install.chart.store'), $this->chartAnswers());

        foreach (['install.database', 'install.owner', 'install.business', 'install.currency', 'install.fiscal-year', 'install.chart', 'install.done'] as $route) {
            $html = $this->get(route($route))->getContent();

            $this->assertStringContainsString('name="_token"', $html, "{$route}: no forgery token");
            $this->assertMatchesRegularExpression('~<form method="post" action="[^"]*/install/[a-z-]+"~', $html, "{$route}: form does not post to the wizard");
        }
    }

    public function test_the_setup_pages_are_not_cached(): void
    {
        // Pages that carry or follow a form must not be kept by a shared cache.
        $cacheControl = (string) $this->get(route('install.database'))->headers->get('Cache-Control');

        $this->assertStringNotContainsString('public', $cacheControl);
    }
}
