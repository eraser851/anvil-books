<?php

namespace Tests\Feature\Install;

use Anvil\Platform\InstallState;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * The steps run in order: welcome, database, owner, business, currency,
 * fiscal year, chart of accounts, review. A step opens only when every step before it is done.
 */
class InstallStepOrderTest extends TestCase
{
    use StartsUninstalled;
    use WalksTheSetupWizard;

    /**
     * @return array<string, array{0: string}>
     */
    public static function laterSteps(): array
    {
        return [
            'owner' => ['install.owner'],
            'business' => ['install.business'],
            'currency' => ['install.currency'],
            'fiscal year' => ['install.fiscal-year'],
            'chart' => ['install.chart'],
            'review' => ['install.done'],
        ];
    }

    #[DataProvider('laterSteps')]
    public function test_a_later_step_sends_you_back_to_the_database_step_at_first(string $route): void
    {
        $this->get(route($route))->assertRedirect(route('install.database'));
    }

    public function test_the_welcome_and_database_steps_are_open_from_the_start(): void
    {
        $this->get(route('install.welcome'))->assertOk();
        $this->get(route('install.database'))->assertOk();
    }

    public function test_each_finished_step_opens_exactly_the_next_one(): void
    {
        // After the database step: the owner step is open, the rest are not.
        $this->post(route('install.database.store'), $this->sqliteAnswers());
        $this->get(route('install.owner'))->assertOk();
        $this->get(route('install.business'))->assertRedirect(route('install.owner'));
        $this->get(route('install.chart'))->assertRedirect(route('install.owner'));
        $this->get(route('install.done'))->assertRedirect(route('install.owner'));

        // After the owner step.
        $this->post(route('install.owner.store'), $this->ownerAnswers());
        $this->get(route('install.business'))->assertOk();
        $this->get(route('install.chart'))->assertRedirect(route('install.business'));
        $this->get(route('install.done'))->assertRedirect(route('install.business'));

        // After the business step.
        $this->post(route('install.business.store'), $this->businessAnswers());
        $this->get(route('install.currency'))->assertOk();
        $this->get(route('install.fiscal-year'))->assertRedirect(route('install.currency'));
        $this->get(route('install.chart'))->assertRedirect(route('install.currency'));
        $this->get(route('install.done'))->assertRedirect(route('install.currency'));

        // After the currency step.
        $this->post(route('install.currency.store'), $this->currencyAnswers());
        $this->get(route('install.fiscal-year'))->assertOk();
        $this->get(route('install.chart'))->assertRedirect(route('install.fiscal-year'));
        $this->get(route('install.done'))->assertRedirect(route('install.fiscal-year'));

        // After the fiscal-year step.
        $this->post(route('install.fiscal-year.store'), $this->fiscalYearAnswers());
        $this->get(route('install.chart'))->assertOk();
        $this->get(route('install.done'))->assertRedirect(route('install.chart'));

        // After the chart step: everything is open.
        $this->post(route('install.chart.store'), $this->chartAnswers());
        $this->get(route('install.done'))->assertOk();
    }

    public function test_a_step_form_cannot_be_posted_ahead_of_its_turn(): void
    {
        $this->post(route('install.owner.store'), $this->ownerAnswers())->assertRedirect(route('install.database'));
        $this->post(route('install.business.store'), $this->businessAnswers())->assertRedirect(route('install.database'));
        $this->post(route('install.currency.store'), $this->currencyAnswers())->assertRedirect(route('install.database'));
        $this->post(route('install.fiscal-year.store'), $this->fiscalYearAnswers())->assertRedirect(route('install.database'));
        $this->post(route('install.chart.store'), $this->chartAnswers())->assertRedirect(route('install.database'));
        $this->post(route('install.finish'))->assertRedirect(route('install.database'));

        // None of that was kept.
        $this->assertNull(session('install.steps.owner'));
        $this->assertNull(session('install.steps.business'));
        $this->assertNull(session('install.steps.currency'));
        $this->assertNull(session('install.steps.fiscal-year'));
        $this->assertNull(session('install.steps.chart'));
    }

    public function test_skipping_the_owner_step_does_not_let_the_business_form_through(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers());

        $this->post(route('install.business.store'), $this->businessAnswers())->assertRedirect(route('install.owner'));
        $this->assertNull(session('install.steps.business'));
    }

    public function test_finishing_early_writes_nothing(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers());
        $this->post(route('install.owner.store'), $this->ownerAnswers());

        $this->post(route('install.finish'))->assertRedirect(route('install.business'));

        $this->assertFileDoesNotExist(app(InstallState::class)->path());
        $this->assertFileDoesNotExist($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json');
    }

    public function test_a_step_that_failed_validation_is_not_counted_as_done(): void
    {
        $this->post(route('install.database.store'), ['driver' => 'oracle'])->assertSessionHasErrors('driver');

        $this->get(route('install.owner'))->assertRedirect(route('install.database'));
    }

    public function test_back_works_from_every_step_and_keeps_the_answers(): void
    {
        $this->completeEverySetupStep();

        // The review page links back to the chart step, and each step to the one before it.
        $this->get(route('install.done'))->assertOk()->assertSee(route('install.chart'), false);
        $this->get(route('install.chart'))->assertOk()->assertSee(route('install.fiscal-year'), false)
            ->assertSee('value="template" checked', false);
        $this->get(route('install.fiscal-year'))->assertOk()->assertSee(route('install.currency'), false)
            ->assertSee('value="1" selected', false);
        $this->get(route('install.currency'))->assertOk()->assertSee(route('install.business'), false)
            ->assertSee('value="USD" selected', false);
        $this->get(route('install.business'))->assertOk()->assertSee(route('install.owner'), false)
            ->assertSee('value="Test Studio"', false)
            ->assertSee('1 Test Lane');
        $this->get(route('install.owner'))->assertOk()->assertSee(route('install.database'), false)
            ->assertSee('value="Pat Owner"', false)
            ->assertSee('value="pat@example.test"', false);
        $this->get(route('install.database'))->assertOk()->assertSee(route('install.welcome'), false)
            ->assertSee('value="books.sqlite"', false)
            ->assertSee('value="sqlite" checked', false);
    }

    public function test_going_back_and_changing_an_answer_keeps_the_later_steps(): void
    {
        $this->completeEverySetupStep();

        $this->post(route('install.business.store'), ['name' => 'Renamed Studio', 'address' => ''])
            ->assertRedirect(route('install.currency'));

        // Everything after it is still done, so the review page is still open.
        $this->get(route('install.done'))->assertOk()->assertSee('Renamed Studio')->assertDontSee('Test Studio');
    }

    public function test_an_owner_who_comes_back_can_leave_the_passwords_empty_to_keep_them(): void
    {
        $this->completeEverySetupStep();
        $before = session('install.steps.owner.password_hash');

        $this->get(route('install.owner'))->assertSee('Leave both boxes empty to keep it.');

        $this->post(route('install.owner.store'), ['name' => 'Pat Renamed', 'email' => 'pat@example.test', 'password' => '', 'password_confirmation' => ''])
            ->assertRedirect(route('install.business'))
            ->assertSessionHasNoErrors();

        $this->assertSame('Pat Renamed', session('install.steps.owner.name'));
        $this->assertSame($before, session('install.steps.owner.password_hash'));
    }

    public function test_the_owner_password_is_required_the_first_time(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers());

        $this->post(route('install.owner.store'), ['name' => 'Pat Owner', 'email' => 'pat@example.test', 'password' => '', 'password_confirmation' => ''])
            ->assertSessionHasErrors('password');
    }
}
