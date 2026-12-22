<?php

namespace Tests\Feature\Expenses;

use App\Contacts\Contacts;
use App\Expenses\VendorRefunds;
use App\History\Action;
use App\Models\Expense;
use App\Models\HistoryEntry;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsExpenses;
use Tests\TestCase;

/**
 * Recording a vendor refund (App\Expenses\VendorRefunds): what it writes and
 * posts; the vendor it needs; the expense it may name, given back in part, in
 * full and never above it; and the rules it shares with an expense.
 */
class VendorRefundsTest extends TestCase
{
    use RecordsExpenses;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
    }

    private function left(Expense $expense): int
    {
        return app(VendorRefunds::class)->leftToRefund($expense);
    }

    public function test_a_refund_takes_the_money_account_up_and_its_lines_accounts_down(): void
    {
        $vendor = $this->vendor();
        $expense = $this->recordExpense($this->expenseForm(['amount_minor' => 41860], [['1500', 34900], ['5010', 6960]]), 'charge');
        $refund = $this->recordRefund($this->expenseForm(
            ['amount_minor' => 6960, 'memo' => 'Parts returned', 'refunds_expense_id' => $expense->id],
            [['5010', 7960, 'Felts returned'], ['6050', -1000, 'Restocking fee']],
        ), 'back');

        $this->assertSame(['vendor_refund', $vendor->id, $expense->id, 6960, 'Parts returned'], [$refund->kind, $refund->contact_id, $refund->refunds_expense_id, $refund->amount_minor, $refund->memo]);
        $this->assertSame([[7960, 'Felts returned'], [-1000, 'Restocking fee']], $refund->lines()->get()->map(static fn ($line): array => [$line->amount_minor, $line->memo])->all(), 'the row keeps the amounts as typed');
        $entry = $this->entryOf($refund);
        $this->assertSame(['vendor_refund', 'vendor_refund', $refund->id, 'refunded', "Refund {$refund->id} from Keyline Parts Supply, card"], [$entry->kind, $entry->source_type, $entry->source_id, $entry->source_event, $entry->memo]);
        $this->assertSame([['2010', 6960, $vendor->id, null], ['5010', -7960, $vendor->id, 'Felts returned'], ['6050', 1000, $vendor->id, 'Restocking fee']], $this->postedLines($entry->id));

        $history = HistoryEntry::query()->where('action', Action::VENDOR_REFUND_RECORDED)->sole();
        $this->assertSame([Action::SUBJECT_EXPENSE, $refund->id, $expense->id, $entry->number], [$history->subject_type, $history->subject_id, $history->new_values['refunds_expense_id'], $history->new_values['entry']]);
    }

    public function test_an_expense_is_refunded_in_part_then_in_full_and_never_above_it(): void
    {
        $expense = $this->recordExpense($this->expenseForm(['amount_minor' => 41860]), 'charge');
        $form = fn (int $amount): array => $this->expenseForm(['amount_minor' => $amount, 'refunds_expense_id' => $expense->id]);
        $this->assertSame(41860, $this->left($expense));

        $refused = $this->assertRefusedFor(['refund_over_expense'], fn () => $this->recordRefund($form(50000), 'over'));
        $this->assertSame("Expense {$expense->id} is \$418.60. A refund of it can be at most \$418.60; \$500.00 is \$81.40 more.", $refused->refusals()[0]->sentence);

        $this->recordRefund($form(6960), 'part');
        $this->assertSame(34900, $this->left($expense));

        $refused = $this->assertRefusedFor(['refund_over_expense'], fn () => $this->recordRefund($form(34901), 'a cent over the rest'));
        $this->assertSame("Expense {$expense->id} is \$418.60, and \$69.60 of it is refunded already. A refund of it can be at most \$349.00; \$349.01 is \$0.01 more.", $refused->refusals()[0]->sentence);

        $this->recordRefund($form(34900), 'the rest');
        $this->assertSame(0, $this->left($expense));
        $this->assertRefusedFor(['refund_over_expense'], fn () => $this->recordRefund($form(1), 'one more cent'));
    }

    public function test_a_void_refund_gives_its_amount_back_to_the_expense(): void
    {
        $expense = $this->recordExpense($this->expenseForm(), 'charge');
        $form = $this->expenseForm(['refunds_expense_id' => $expense->id]);
        $first = $this->recordRefund($form, 'first');
        $this->assertSame(0, $this->left($expense));

        $this->voidOf($first);
        $this->assertSame(5000, $this->left($expense));
        $this->recordRefund($form, 'again');
        $this->assertSame(0, $this->left($expense));
    }

    public function test_a_refund_names_only_an_expense_of_the_same_vendor_that_is_not_void(): void
    {
        $expense = $this->recordExpense($this->expenseForm(), 'charge');
        $refund = $this->recordRefund($this->expenseForm(), 'rebate');
        $draw = $this->recordExpense($this->expenseForm(['contact_id' => null], [['3020', 5000]]), 'draw');
        $void = $this->recordExpense($this->expenseForm(), 'void');
        $this->voidOf($void);

        $cases = [
            'one that does not exist' => [[], 999999, 'does not exist'],
            'something that is not an id' => [[], 'the last one', 'does not exist'],
            'another vendor\'s' => [['contact_id' => $this->vendor('Corliss Fuel and Auto')->id], $expense->id, "Expense {$expense->id} is not one of Corliss Fuel and Auto's expenses."],
            'one with no vendor' => [[], $draw->id, 'is not one of Keyline Parts Supply\'s expenses'],
            'a refund' => [[], $refund->id, "Refund {$refund->id} is not an expense"],
            'a void one' => [[], $void->id, "Expense {$void->id} was voided on May 10, 2027"],
        ];

        foreach ($cases as $what => [$fields, $id, $words]) {
            // Too much as well: how much is left is not said of an expense the refund may not name.
            $refused = $this->assertRefusedFor(['refund_link_not_allowed'], fn () => $this->recordRefund($this->expenseForm($fields + ['refunds_expense_id' => $id, 'amount_minor' => 9900]), $what), $what);
            $this->assertStringContainsString($words, $refused->refusals()[0]->sentence, $what);
        }
    }

    public function test_a_refund_is_dated_on_or_after_the_expense_it_names(): void
    {
        $expense = $this->recordExpense($this->expenseForm(), 'charge');
        $form = fn (string $date, int $amount = 2000): array => $this->expenseForm(['expense_date' => $date, 'amount_minor' => $amount, 'refunds_expense_id' => $expense->id]);

        $refused = $this->assertRefusedFor(['refund_before_expense'], fn () => $this->recordRefund($form('2027-05-09'), 'the day before'));
        $this->assertSame("Expense {$expense->id} is dated May 10, 2027, so a refund of it can't be dated May 9, 2027. Date it on or after that.", $refused->refusals()[0]->sentence);

        // Too early and too much are both said.
        $this->assertRefusedFor(['refund_before_expense', 'refund_over_expense'], fn () => $this->recordRefund($form('2027-05-09', 5001), 'early and over'));

        // One that names no expense may be dated before any of them.
        $this->recordRefund($this->expenseForm(['expense_date' => '2027-05-09', 'amount_minor' => 2000]), 'a rebate the day before');
        $this->assertSame(5000, $this->left($expense));

        $this->recordRefund($form('2027-05-10'), 'the same day');
        $this->assertSame(3000, $this->left($expense));
    }

    public function test_a_refund_that_names_no_expense_has_no_limit_and_leaves_every_expense_as_it_was(): void
    {
        $expense = $this->recordExpense($this->expenseForm(), 'charge');
        $rebate = $this->recordRefund($this->expenseForm(['amount_minor' => 900000, 'account_id' => $this->accountId('1010'), 'method' => null]), 'rebate');

        $this->assertNull($rebate->refunds_expense_id);
        $this->assertSame(5000, $this->left($expense));
    }

    public function test_a_refund_needs_a_vendor_and_a_retired_one_will_do(): void
    {
        $this->assertRefusedFor(['vendor_required'], fn () => $this->recordRefund($this->expenseForm(['contact_id' => null], [['2100', 5000]]), 'nobody'));
        $this->assertRefusedFor(['unknown_contact'], fn () => $this->recordRefund($this->expenseForm(['contact_id' => 999999]), 'no such vendor'));

        $vendor = $this->vendor();
        app(Contacts::class)->retire($vendor);
        $this->assertTrue($this->recordRefund($this->expenseForm(), 'from a retired vendor')->wasRecentlyCreated);

        $contact = $this->customerOnly();
        $this->recordRefund($this->expenseForm(['contact_id' => $contact->id]), 'from a customer');
        $this->assertTrue($contact->fresh()?->is_vendor);
    }

    public function test_a_refund_keeps_an_expenses_rules(): void
    {
        $refused = $this->assertRefusedFor(
            ['date_in_closed_books', 'account_not_money', 'method_invalid', 'too_long', 'account_not_allowed_on_expense', 'lines_not_equal_amount'],
            fn () => $this->recordRefund($this->expenseForm(
                ['expense_date' => '2026-12-31', 'account_id' => $this->accountId('5010'), 'method' => 'barter', 'reference' => str_repeat('x', 101)],
                [['1010', 4999]],
            ), 'all of it'),
        );
        $this->assertStringContainsString('so a refund can\'t be dated December 31, 2026', $refused->refusals()[0]->sentence);
        $this->assertSame('The lines add up to $49.99, $0.01 less than the refund of $50.00.', $refused->refusals()[5]->sentence);

        $this->assertRefusedFor(['no_lines'], fn () => $this->recordRefund($this->expenseForm([], []), 'no lines'));
        $this->assertRefusedFor(['amount_not_above_zero'], fn () => $this->recordRefund($this->expenseForm(['amount_minor' => 0], [['5010', 5000]]), 'nothing'));
    }

    public function test_the_same_request_key_returns_the_first_refund(): void
    {
        $expense = $this->recordExpense($this->expenseForm(), 'charge');
        $form = $this->expenseForm(['refunds_expense_id' => $expense->id]);
        $first = $this->recordRefund($form, 'form');
        $before = $this->rowsWritten();

        // The whole expense is refunded, so a second form would be refused; the same form is answered.
        foreach ([$form, ['amount_minor' => 1] + $form] as $sent) {
            $again = $this->recordRefund($sent, 'form');
            $this->assertSame([$first->id, 5000, false], [$again->id, $again->amount_minor, $again->wasRecentlyCreated]);
        }

        $this->assertSame($before, $this->rowsWritten());
        $this->assertSame(1, DB::table('expenses')->where('kind', 'vendor_refund')->count());
    }
}
