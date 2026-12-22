<?php

namespace Tests\Feature\Expenses;

use App\Contacts\Contacts;
use App\Expenses\ExpenseForms;
use App\Expenses\Expenses;
use App\History\Action;
use App\Journal\JournalDrafts;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Dates;
use App\Ledger\EntrySources;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Reversal;
use App\Models\Expense;
use App\Models\HistoryEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsExpenses;
use Tests\TestCase;

/**
 * Recording an expense (App\Expenses\Expenses): what it writes and posts, for
 * one line and for several; each refusal, alone and together, writing nothing;
 * the request key; the vendor; and that its entry is not reversed by hand.
 */
class ExpensesTest extends TestCase
{
    use RecordsExpenses;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
    }

    public function test_an_expense_with_one_line_is_written_whole_and_posts_two_lines(): void
    {
        $vendor = $this->vendor('Corliss Fuel and Auto');
        $before = $this->rowsWritten();

        $expense = $this->recordExpense($this->expenseForm(
            ['contact_id' => $vendor->id, 'account_id' => $this->accountId('1010'), 'amount_minor' => 7510, 'method' => 'debit_card', 'reference' => ' 88 ', 'memo' => ' Van service '],
            [['6030', 7510, 'Oil and filters']],
        ), 'one');

        $this->assertTrue($expense->wasRecentlyCreated);
        $stored = Expense::query()->with('lines')->findOrFail($expense->id);
        $this->assertSame(
            ['expense', $vendor->id, $this->accountId('1010'), 7510, 'debit_card', '88', 'Van service', null, null, null, null, md5('one'), 1],
            [$stored->kind, $stored->contact_id, $stored->account_id, $stored->amount_minor, $stored->method, $stored->reference, $stored->memo, $stored->refunds_expense_id, $stored->tax_from, $stored->tax_to, $stored->copied_from_expense_id, $stored->request_key, $stored->recorded_by],
        );
        $this->assertSame('2027-05-10', substr((string) $stored->expense_date, 0, 10));
        $this->assertSame('2027-05-10 12:00:00', $stored->recorded_at->format('Y-m-d H:i:s'));
        $this->assertSame([[1, $this->accountId('6030'), 7510, 'Oil and filters']], $stored->lines->map(static fn ($line): array => [$line->line_no, $line->account_id, $line->amount_minor, $line->memo])->all());

        $entry = $this->entryOf($expense);
        $this->assertSame(['expense', 'expense', $expense->id, 'paid'], [$entry->kind, $entry->source_type, $entry->source_id, $entry->source_event]);
        $this->assertSame("Expense {$expense->id}, Corliss Fuel and Auto, debit card 88", $entry->memo);
        // The vendor on every line, the money line first and without a memo.
        $this->assertSame([['1010', -7510, $vendor->id, null], ['6030', 7510, $vendor->id, 'Oil and filters']], $this->postedLines($entry->id));

        // One document, one entry, and a history line for each, made together.
        $after = $this->rowsWritten();
        $this->assertSame([1, 1, 1, 1, 2, 2], array_map(static fn (string $table): int => $after[$table] - $before[$table], ['next number', 'expenses', 'expense_lines', 'ledger_entries', 'ledger_lines', 'activity_history']));
        $history = HistoryEntry::query()->where('action', Action::EXPENSE_RECORDED)->sole();
        $this->assertSame([Action::SUBJECT_EXPENSE, $expense->id, null], [$history->subject_type, $history->subject_id, $history->old_values]);
        $this->assertEquals([
            'contact_id' => $vendor->id, 'expense_date' => '2027-05-10', 'amount_minor' => 7510, 'method' => 'debit_card', 'reference' => '88', 'account_id' => $this->accountId('1010'),
            'entry' => $entry->number, 'lines' => [['account_id' => $this->accountId('6030'), 'amount_minor' => 7510]],
        ], $history->new_values);
        $this->assertSame($history->batch, HistoryEntry::query()->where('action', Action::ENTRY_POSTED)->where('subject_id', $entry->id)->sole()->batch);
    }

    public function test_a_split_posts_one_ledger_line_for_each_line_of_the_form_and_adds_none_together(): void
    {
        $vendor = $this->vendor();
        // Equipment, parts, a credit on the same charge on the same account, a bill on payables, a loan and the owner's draw.
        $expense = $this->recordExpense($this->expenseForm(['amount_minor' => 50000], [
            ['1500', 34900, 'Key-leveling tool'], ['5010', 14000, 'Hammer shanks'], ['5010', -1500, 'Returned core'],
            ['2100', 1000], ['2700', 600], ['3020', 1000],
        ]), 'split');

        $this->assertSame([
            ['2010', -50000, $vendor->id, null],
            ['1500', 34900, $vendor->id, 'Key-leveling tool'],
            ['5010', 14000, $vendor->id, 'Hammer shanks'],
            ['5010', -1500, $vendor->id, 'Returned core'],
            ['2100', 1000, $vendor->id, null],
            ['2700', 600, $vendor->id, null],
            ['3020', 1000, $vendor->id, null],
        ], $this->postedLines($expense->entry_id));
        $this->assertSame([1, 2, 3, 4, 5, 6], $expense->lines()->pluck('line_no')->all());
        $this->assertSame(50000, (int) $expense->lines()->sum('amount_minor'));
    }

    public function test_an_expense_needs_no_vendor_no_method_and_no_reference(): void
    {
        $draw = $this->recordExpense($this->expenseForm(['contact_id' => null, 'account_id' => $this->accountId('1010'), 'method' => null], [['3020', 5000]]), 'draw');
        $this->assertNull($draw->contact_id);
        $this->assertSame("Expense {$draw->id}", $this->entryOf($draw)->memo);
        $this->assertSame([['1010', -5000, null, null], ['3020', 5000, null, null]], $this->postedLines($draw->entry_id));

        $numbered = $this->recordExpense($this->expenseForm(['contact_id' => '', 'method' => '', 'reference' => 'A-7']), 'numbered');
        $this->assertSame([null, null, "Expense {$numbered->id}, A-7"], [$numbered->contact_id, $numbered->method, $this->entryOf($numbered)->memo]);
    }

    public function test_the_date_is_today_when_left_out_and_must_be_a_date(): void
    {
        $form = $this->expenseForm();
        unset($form['expense_date']);
        $this->assertSame('2027-05-10', substr((string) $this->recordExpense($form, 'today')->fresh()?->expense_date, 0, 10));

        $this->assertRefusedFor(['date_invalid'], fn () => $this->recordExpense($this->expenseForm(['expense_date' => '2027-02-30']), 'no such day'));
    }

    public function test_the_day_the_books_start_takes_an_expense_and_the_day_before_does_not(): void
    {
        app(Lock::class)->reopen(null, 'To date an expense on the first day');
        $start = (string) app(Lock::class)->booksStart();

        $this->assertSame($start, substr((string) $this->recordExpense($this->expenseForm(['expense_date' => $start]), 'first day')->fresh()?->expense_date, 0, 10));
        $this->assertRefusedFor(['before_books_start'], fn () => $this->recordExpense($this->expenseForm(['expense_date' => Dates::addDays($start, -1)]), 'the day before'));
    }

    public function test_every_refusal_writes_nothing(): void
    {
        $retired = app(Contacts::class)->create(['name' => 'Old Mill Supply', 'is_customer' => false, 'is_vendor' => true]);
        app(Contacts::class)->retire($retired);
        $closedBank = app(ChartOfAccounts::class)->create(['code' => '1015', 'name' => 'Old checking', 'type' => 'asset', 'subtype' => 'bank']);
        app(ChartOfAccounts::class)->retire($closedBank);

        $cases = [
            'no vendor row' => [['unknown_contact'], ['contact_id' => 999999], null],
            'a vendor that is not an id' => [['unknown_contact'], ['contact_id' => 'Keyline'], null],
            'a retired vendor' => [['vendor_retired'], ['contact_id' => $retired->id], null],
            'closed books' => [['date_in_closed_books'], ['expense_date' => '2026-12-31'], null],
            'before the books' => [['date_in_closed_books', 'before_books_start'], ['expense_date' => '2025-06-30'], null],
            'an amount of zero' => [['amount_not_above_zero'], ['amount_minor' => 0], [['5010', 5000]]],
            'an amount below zero' => [['amount_not_above_zero'], ['amount_minor' => -5000], [['5010', -5000]]],
            'no amount' => [['amount_not_above_zero'], ['amount_minor' => 'fifty'], [['5010', 5000]]],
            'too large' => [['amount_too_large', 'amount_too_large'], ['amount_minor' => ExpenseForms::AMOUNT_LIMIT + 1], null],
            'a line too far below zero' => [['amount_too_large'], [], [['5010', -ExpenseForms::AMOUNT_LIMIT - 1], ['5010', 5000]]],
            'paid from an expense account' => [['account_not_money'], ['account_id' => $this->accountId('6040')], null],
            'paid from a retired bank account' => [['account_not_money'], ['account_id' => $closedBank->id], null],
            'paid from no account' => [['account_not_money'], ['account_id' => 999999], null],
            'an unknown method' => [['method_invalid'], ['method' => 'barter'], null],
            'a long reference' => [['too_long'], ['reference' => str_repeat('é', 101)], null],
            'a long memo' => [['too_long'], ['memo' => str_repeat('é', 501)], null],
            'no lines' => [['no_lines'], [], []],
            'lines that are not a list' => [['no_lines'], ['lines' => 'all of it'], null],
            'a hundred and one lines' => [['too_many_lines'], ['amount_minor' => 101], array_fill(0, 101, ['5010', 1])],
            'a line of zero' => [['zero_line'], [], [['5010', 5000], ['6050', 0]]],
            'a line with no amount' => [['amount_invalid'], [], [['5010', 5000], ['6050', null]]],
            'a line with no account' => [['unknown_account'], [], [[null, 5000]]],
            'a line on a retired account' => [['retired_account'], [], [['6110', 5000]]],
            'a line with a long memo' => [['too_long'], [], [['5010', 5000, str_repeat('é', 256)]]],
            'lines a cent short' => [['lines_not_equal_amount'], [], [['5010', 4999]]],
            'lines a cent over' => [['lines_not_equal_amount'], [], [['5010', 4000], ['6050', 1001]]],
            'payables and no vendor' => [['payables_needs_vendor'], ['contact_id' => null], [['2100', 5000]]],
        ];

        foreach ($cases as $what => [$reasons, $fields, $lines]) {
            $this->assertRefusedFor($reasons, fn () => $this->recordExpense($this->expenseForm($fields, $lines), $what), $what);
        }
    }

    public function test_a_line_may_not_name_a_money_account_receivables_sales_tax_or_an_account_the_books_keep(): void
    {
        foreach ([
            '1010' => '1010 Checking is a bank account. Use Transfer to move money between your own accounts.',
            '1020' => 'Use Transfer',
            '2010' => '2010 Credit card is a card account. Use Transfer to move money between your own accounts.',
            '1200' => 'only through invoicing',
            '2200' => 'Use the sales tax payment',
            '1050' => 'the role Undeposited funds',
            '1060' => 'the role Card processor clearing',
            '3800' => 'the role Retained earnings',
            '3900' => 'the role Opening balance equity',
        ] as $code => $words) {
            $refused = $this->assertRefusedFor(['account_not_allowed_on_expense'], fn () => $this->recordExpense($this->expenseForm([], [['5010', 4000], [(string) $code, 1000]]), "line on {$code}"), (string) $code);
            $this->assertStringContainsString($words, $refused->refusals()[0]->sentence);
            $this->assertSame(2, $refused->refusals()[0]->line, 'the refusal names the form\'s line');
        }
    }

    public function test_a_line_may_name_every_other_account_in_the_chart(): void
    {
        $refused = ['1010', '1020', '1050', '1060', '1200', '2010', '2200', '3800', '3900', '6110'];
        $allowed = LedgerAccount::query()->whereNotIn('code', $refused)->orderBy('code')->pluck('code')->all();
        $this->assertCount(23, $allowed);

        $expense = $this->recordExpense($this->expenseForm(['amount_minor' => 2300], array_map(static fn (string $code): array => [$code, 100], $allowed)), 'every account');
        $this->assertSame(24, count($this->postedLines($expense->entry_id)));
    }

    public function test_every_refusal_is_named_at_once(): void
    {
        $refused = $this->assertRefusedFor(
            ['date_in_closed_books', 'account_not_money', 'method_invalid', 'payables_needs_vendor', 'zero_line', 'account_not_allowed_on_expense', 'lines_not_equal_amount'],
            fn () => $this->recordExpense($this->expenseForm(
                ['contact_id' => null, 'expense_date' => '2026-12-31', 'account_id' => $this->accountId('6040'), 'method' => 'barter'],
                [['2100', 4000], ['5010', 0], ['1010', 1250]],
            ), 'all of it'),
        );

        $this->assertSame([null, null, null, 1, 2, 3, null], array_map(static fn (Refusal $refusal): ?int => $refusal->line, $refused->refusals()));
        $this->assertSame('The lines add up to $52.50, $2.50 more than the payment of $50.00.', $refused->refusals()[6]->sentence);
    }

    public function test_a_hundred_lines_and_the_longest_fields_go_through(): void
    {
        $form = $this->expenseForm(['amount_minor' => 100, 'reference' => str_repeat('é', 100), 'memo' => str_repeat('é', 500)], array_fill(0, 100, ['5010', 1, str_repeat('é', 255)]));
        $this->assertSame(100, $this->recordExpense($form, 'longest')->lines()->count());

        $largest = $this->recordExpense($this->expenseForm(['amount_minor' => ExpenseForms::AMOUNT_LIMIT]), 'largest');
        $this->assertSame([['2010', -99999999999999], ['5010', 99999999999999]], array_map(static fn (array $line): array => [$line[0], $line[1]], $this->postedLines($largest->entry_id)));
    }

    public function test_the_same_request_key_returns_the_first_expense_whatever_the_form_says_the_second_time(): void
    {
        $first = $this->recordExpense($this->expenseForm(), 'form');
        $before = $this->rowsWritten();

        $again = $this->recordExpense($this->expenseForm(), 'form');
        $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated]);

        // Other content, and content that would be refused: the key decides, as it does for a customer's payment.
        foreach ([$this->expenseForm(['amount_minor' => 9900]), $this->expenseForm(['amount_minor' => 0, 'expense_date' => '2026-01-01'])] as $other) {
            $answer = $this->recordExpense($other, 'form');
            $this->assertSame([$first->id, 5000, false], [$answer->id, $answer->amount_minor, $answer->wasRecentlyCreated]);
        }

        $this->assertSame($before, $this->rowsWritten());
        $this->assertNotSame($first->id, $this->recordExpense($this->expenseForm(), 'another form')->id, 'the same purchase twice is two forms');
    }

    public function test_a_request_key_is_32_hex_characters_and_belongs_to_one_kind_of_form(): void
    {
        $this->recordExpense($this->expenseForm(), 'shared');

        try {
            $this->recordRefund($this->expenseForm(), 'shared');
            $this->fail('an expense was returned for a refund\'s form');
        } catch (LogicException $fault) {
            $this->assertStringContainsString('another kind of document', $fault->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        app(Expenses::class)->record($this->expenseForm(), 'not a key');
    }

    public function test_a_contact_that_was_not_a_vendor_becomes_one_with_a_history_line_in_the_same_batch(): void
    {
        $contact = $this->customerOnly();

        // Refused: it stays as it was.
        $this->assertRefusedFor(['no_lines'], fn () => $this->recordExpense($this->expenseForm(['contact_id' => $contact->id], []), 'refused'));
        $this->assertFalse($contact->fresh()?->is_vendor);

        $expense = $this->recordExpense($this->expenseForm(['contact_id' => $contact->id]), 'first');
        $this->assertSame([true, true], [$contact->fresh()?->is_vendor, $contact->fresh()?->is_customer]);
        $change = HistoryEntry::query()->where('action', Action::CONTACT_CHANGED)->where('subject_id', $contact->id)->sole();
        $this->assertSame([['is_vendor' => false], ['is_vendor' => true]], [$change->old_values, $change->new_values]);
        $this->assertSame(HistoryEntry::query()->where('action', Action::EXPENSE_RECORDED)->where('subject_id', $expense->id)->sole()->batch, $change->batch);

        $this->recordExpense($this->expenseForm(['contact_id' => $contact->id]), 'second');
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::CONTACT_CHANGED)->where('subject_id', $contact->id)->count(), 'it is marked once');
    }

    public function test_it_joins_the_callers_transaction(): void
    {
        $before = $this->rowsWritten();
        DB::beginTransaction();
        $this->recordExpense($this->expenseForm(), 'undone');
        DB::rollBack();
        $this->assertSame($before, $this->rowsWritten());
    }

    public function test_the_journal_names_an_expense_and_its_entry_is_not_reversed_by_hand(): void
    {
        $expense = $this->recordExpense($this->expenseForm(), 'named');
        $refund = $this->recordRefund($this->expenseForm(), 'named refund');

        $described = app(EntrySources::class)->describe([$this->entryOf($expense), $this->entryOf($refund)]);
        $this->assertSame(['before' => '', 'name' => "Expense {$expense->id}", 'url' => route('expenses.show', $expense), 'kind' => 'expense', 'correctedBy' => 'by a void', 'reversal' => false], $described[$expense->entry_id]);
        $this->assertSame(["Refund {$refund->id}", 'vendor refund'], [$described[$refund->entry_id]['name'], $described[$refund->entry_id]['kind']]);

        foreach ([$expense, $refund] as $document) {
            $refused = $this->assertRefusedFor([Reasons::ENTRY_FROM_DOCUMENT], fn () => app(Reversal::class)->reverse($document->entry_id, '2027-05-10'));
            $this->assertStringContainsString('was posted by '.lcfirst($document->label()).', so it is corrected from the document: void it there.', $refused->refusals()[0]->sentence);
        }

        // The entry's page shows where it came from; a journal entry is reversed as before.
        $this->get(route('journal.entry', $expense->entry_id))->assertOk()->assertSee("Expense {$expense->id}");
        $journal = LedgerEntry::query()->where('source_type', JournalDrafts::SOURCE_TYPE)->whereNull('reverses_entry_id')->where('entry_date', '>', '2027-01-01')->firstOrFail();
        $this->assertSame($journal->id, app(Reversal::class)->reverse($journal, '2027-05-10')->reverses_entry_id);
    }
}
