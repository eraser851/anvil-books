<?php

namespace Tests\Feature\Expenses;

use App\Expenses\Vendors;
use App\History\Action;
use App\Ledger\ChartOfAccounts;
use App\Models\Contact;
use App\Models\HistoryEntry;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsExpenses;
use Tests\TestCase;

/**
 * A vendor's default account (App\Expenses\Vendors): set, changed and taken
 * away with a history line each, refused where a line could not name it, and
 * only ever a start for a form.
 */
class VendorsTest extends TestCase
{
    use RecordsExpenses;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
    }

    private function set(Contact $vendor, ?string $code): Contact
    {
        return app(Vendors::class)->setDefaultAccount($vendor, $code === null ? null : $this->accountId($code));
    }

    public function test_it_is_set_changed_and_taken_away_with_a_history_line_each(): void
    {
        $vendor = $this->vendor();
        $this->assertNull(app(Vendors::class)->startingAccount($vendor));

        $this->assertSame('5010', app(Vendors::class)->startingAccount($this->set($vendor, '5010'))?->code);
        $this->set($vendor, '5010');
        // Payables will do: an expense that starts there names its vendor.
        $this->set($vendor, '2100');
        $this->assertNull($this->set($vendor, null)->default_account_id);

        $this->assertSame([
            [null, $this->accountId('5010')], [$this->accountId('5010'), $this->accountId('2100')], [$this->accountId('2100'), null],
        ], HistoryEntry::query()->where('action', Action::VENDOR_CHANGED)->where('subject_id', $vendor->id)->orderBy('id')->get()
            ->map(static fn (HistoryEntry $line): array => [$line->old_values['default_account_id'], $line->new_values['default_account_id']])->all(), 'setting the account it has writes nothing');
    }

    public function test_it_is_refused_where_a_line_could_not_name_it(): void
    {
        $vendor = $this->vendor();

        foreach (['1010', '2010', '1200', '2200', '3900'] as $code) {
            $this->assertRefusedFor(['account_not_allowed_on_expense'], fn () => $this->set($vendor, $code), $code);
        }

        $this->assertRefusedFor(['retired_account'], fn () => $this->set($vendor, '6110'));
        $this->assertRefusedFor(['unknown_account'], fn () => app(Vendors::class)->setDefaultAccount($vendor, 999999));
        $customer = $this->customerOnly();
        $this->assertRefusedFor(['not_a_vendor'], fn () => $this->set($customer, '5010'));
        $this->assertNull($vendor->fresh()?->default_account_id);
    }

    public function test_it_only_starts_a_form(): void
    {
        $vendor = $this->set($this->vendor(), '6070');

        // An expense's lines are the form's, never the vendor's.
        $this->assertRefusedFor(['no_lines'], fn () => $this->recordExpense($this->expenseForm([], []), 'no lines'));
        $expense = $this->recordExpense($this->expenseForm(), 'another account');
        $before = $this->postedLines($expense->entry_id);
        $this->assertSame('5010', $before[1][0]);

        // Changing it changes nothing recorded.
        $this->set($vendor, '6050');
        $this->assertSame($before, $this->postedLines($expense->entry_id));

        // Retired since it was set: the form starts empty.
        $this->set($vendor, '6070');
        app(ChartOfAccounts::class)->retire($this->accountId('6070'));
        $this->assertNull(app(Vendors::class)->startingAccount($vendor->fresh()));
        $this->assertSame($this->accountId('6070'), $vendor->fresh()?->default_account_id);
    }
}
