<?php

namespace Tests\Feature\Install;

use Anvil\Platform\Http\Middleware\EnsureInstallStep;
use Anvil\Platform\Install\OrganizationStep;
use Anvil\Platform\Install\SetupSteps;
use Anvil\Platform\Install\Wizard;
use Anvil\Platform\SettingsStore;
use App\Install\ChartStep;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * The setup wizard takes its steps after the owner from the product
 * (config('anvil.install.steps')) and its words from product.json. Books has the
 * business and the chart of accounts; another product, such as Anvil Keep, may
 * have only the platform's step, under its own word ("household").
 */
class SetupStepsTest extends TestCase
{
    use AssertsStrictMarkup;
    use RunsOnEngines;
    use StartsUninstalled;
    use WalksTheSetupWizard;

    /** A product with only the platform's own step, worded for a household. */
    private function asAnotherProduct(): void
    {
        config([
            'anvil.install.steps' => [OrganizationStep::class],
            'anvil.words.organization' => 'household',
            'anvil.words.organization_help' => '',
            'anvil.words.prerelease' => '',
        ]);
    }

    public function test_books_has_the_business_the_currency_the_fiscal_year_and_the_chart_of_accounts(): void
    {
        $this->assertSame(['business', 'currency', 'fiscal-year', 'chart'], SetupSteps::names());
        $this->assertSame(['welcome', 'database', 'owner', 'business', 'currency', 'fiscal-year', 'chart', 'done'], Wizard::steps());
        $this->assertSame(7, Wizard::total());
        $this->assertSame('currency', Wizard::next('business'));
        $this->assertSame('fiscal-year', Wizard::next('currency'));
        $this->assertSame('chart', Wizard::next('fiscal-year'));
        $this->assertSame('done', Wizard::next('chart'));
        $this->assertSame('chart', Wizard::previous('done'));
        $this->assertSame(['business', 'timezone', 'lock_minutes', 'currency', 'fiscal_year_start_month', 'chart_of_accounts'], (new SettingsStore)->carriedFields());
    }

    public function test_the_steps_guard_is_the_routers_own_alias_so_an_application_alias_list_cannot_drop_it(): void
    {
        // Laravel's Middleware::alias() replaces its whole list, so the platform adds "install.step" to the
        // router itself (PlatformServiceProvider), where an application's own aliases are added beside it.
        $this->assertSame(EnsureInstallStep::class, app('router')->getMiddleware()['install.step'] ?? null);
    }

    public function test_a_product_with_only_the_platform_step_skips_straight_to_the_review(): void
    {
        $this->asAnotherProduct();

        $this->assertSame(['welcome', 'database', 'owner', 'business', 'done'], Wizard::steps());
        $this->assertSame(4, Wizard::total());

        $this->get(route('install.welcome'))
            ->assertOk()
            ->assertSee('You will choose a database, create your account and name your household.')
            ->assertDontSee('chart of accounts')
            ->assertDontSee('The bookkeeping itself');

        $this->post(route('install.database.store'), $this->sqliteAnswers())->assertRedirect(route('install.owner'));
        $this->post(route('install.owner.store'), $this->ownerAnswers())->assertRedirect(route('install.business'));

        $page = $this->get(route('install.business'))->assertOk();
        $page->assertSee('Step 3 of 4');
        $page->assertSee('Your household');
        $page->assertSee('Household name');
        $page->assertDontSee('documents');
        $this->assertStrictMarkup($page->getContent(), 'household step');

        $this->post(route('install.business.store'), ['name' => ''])->assertSessionHasErrors(['name' => 'Enter the name of your household.']);
        $this->post(route('install.business.store'), ['name' => 'The Rivera household'])->assertRedirect(route('install.done'));

        // Books' own step is not part of this product's wizard.
        $this->get(route('install.chart'))->assertRedirect(route('install.done'));

        $review = $this->get(route('install.done'))->assertOk();
        $review->assertSee('Step 4 of 4');
        $review->assertSee('Household');
        $review->assertSee('The Rivera household');
        $review->assertDontSee('Chart of accounts');
        $review->assertSee('Then you sign in.');
        $review->assertDontSee('created in a later version');
        $review->assertSee(route('install.business'), false);
        $this->assertStrictMarkup($review->getContent(), 'review without the chart step');

        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $settings = json_decode((string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json'), true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame(['database', 'business', 'timezone'], array_keys($settings));
        $this->assertSame(['name' => 'The Rivera household', 'address' => null], $settings['business']);
    }

    public function test_a_product_without_the_chart_step_refuses_its_setting(): void
    {
        $this->asAnotherProduct();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The field "chart_of_accounts" is not allowed in settings.');

        (new SettingsStore)->write(['chart_of_accounts' => 'template']);
    }

    public function test_the_chart_step_checks_its_own_setting(): void
    {
        $step = new ChartStep;

        $this->assertSame('empty', $step->checkSetting('empty'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The setting "chart_of_accounts" must be one of: template, empty, import-later.');

        $step->checkSetting('standard');
    }

    public function test_a_list_of_steps_that_cannot_work_is_refused(): void
    {
        foreach ([[\stdClass::class], [OrganizationStep::class, OrganizationStep::class], ['NoSuchClass']] as $steps) {
            config(['anvil.install.steps' => $steps]);

            try {
                SetupSteps::all();
                $this->fail('A wrong list of steps was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('step', $exception->getMessage());
            }
        }
    }
}
