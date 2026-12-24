<?php

namespace Tests\Feature\Expenses;

use App\Expenses\Expenses;
use App\Expenses\ExpenseVoids;
use App\Expenses\VendorRefunds;
use App\History\Action;
use App\Invoicing\DocumentVoids;
use App\Ledger\Balances;
use App\Ledger\EntrySources;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Reversal;
use App\Ledger\VoidCheck;
use App\Ledger\VoidChecks;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\HistoryEntry;
use App\Models\LedgerEntry;
use App\Models\Transfer;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsExpenses;
use Tests\TestCase;

/**
 * Voids of the four documents (App\Expenses\ExpenseVoids): what one writes and
 * posts, its refusals, once only, that no other way reverses their entries;
 * a refund's expense; "Void and copy"; and the extra rules a later version adds.
 */
class ExpenseVoidsTest extends TestCase
{
    use RecordsExpenses;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->collectTax(504, '2027-05-03', 1);
    }

    /** @return array<string, array{0: Expense|Transfer, 1: string, 2: string}> what => the document, its history action, its history subject */
    private function oneOfEach(string $date = '2027-05-10'): array
    {
        return [
            'an expense' => [$this->recordExpense($this->expenseForm(['expense_date' => $date], [['5010', 7000, 'Felts'], ['6050', -2000]]), 'expense'), Action::EXPENSE_VOIDED, Action::SUBJECT_EXPENSE],
            'an expense with no vendor' => [$this->recordExpense($this->expenseForm(['expense_date' => $date, 'contact_id' => null], [['3020', 5000]]), 'draw'), Action::EXPENSE_VOIDED, Action::SUBJECT_EXPENSE],
            'a refund' => [$this->recordRefund($this->expenseForm(['expense_date' => $date]), 'refund'), Action::VENDOR_REFUND_VOIDED, Action::SUBJECT_EXPENSE],
            'a tax payment' => [$this->recordTaxPayment($this->taxForm(['expense_date' => $date], [['6050', 165]]), 'tax'), Action::SALES_TAX_PAYMENT_VOIDED, Action::SUBJECT_EXPENSE],
            'a transfer' => [$this->recordTransfer($this->transferForm(['transfer_date' => $date]), 'transfer'), Action::TRANSFER_VOIDED, Action::SUBJECT_TRANSFER],
        ];
    }

    /** @return array<int, int> */
    private function balances(string $date): array
    {
        return array_filter(array_map(static fn ($balance): int => $balance->minor(), app(Balances::class)->asOf($date)));
    }

    public function test_a_void_turns_the_entry_around_and_puts_every_balance_back(): void
    {
        $before = $this->balances('2027-05-31');

        foreach ($this->oneOfEach() as $what => [$document, $action, $subject]) {
            $lines = $this->postedLines($document->entry_id);
            $row = $document->fresh()?->getAttributes();
            $rows = $this->rowsWritten();
            $void = $this->voidOf($document, '2027-05-12', '  Entered twice ');

            $this->assertSame(
                [$document instanceof Transfer ? 'transfer' : 'expense', $document->id, '2027-05-12', 'Entered twice', md5("void {$document->label()}"), auth()->id()],
                [$void->document_type, $void->document_id, substr((string) $void->void_date, 0, 10), $void->reason, $void->request_key, $void->voided_by],
                $what,
            );
            $reversal = LedgerEntry::query()->findOrFail($void->reversal_entry_id);
            $this->assertSame(['reversal', 'ledger_entry', $document->entry_id, 'reversed', $document->entry_id, "Void of {$document->label()}: Entered twice"], [$reversal->kind, $reversal->source_type, $reversal->source_id, $reversal->source_event, $reversal->reverses_entry_id, $reversal->memo], $what);
            $this->assertSame(array_map(static fn (array $line): array => [$line[0], -$line[1], $line[2], $line[3]], $lines), $this->postedLines($reversal->id), $what);
            $this->assertSame($row, $document->fresh()?->getAttributes(), "{$what}: the document's own row is as it was");

            $history = HistoryEntry::query()->where('action', $action)->where('subject_id', $document->id)->sole();
            $this->assertSame([$subject, $void->id, '2027-05-12', 'Entered twice', $reversal->number], [$history->subject_type, $history->new_values['void_id'], $history->new_values['void_date'], $history->new_values['reason'], $history->new_values['reversal']], $what);
            $written = array_diff_assoc($this->rowsWritten(), $rows);
            $this->assertSame(['next number', 'voids', 'ledger_entries', 'ledger_lines', 'activity_history'], array_keys($written), $what);
            $this->assertSame([$rows['voids'] + 1, $rows['ledger_entries'] + 1, $rows['activity_history'] + 2], [$written['voids'], $written['ledger_entries'], $written['activity_history']], $what);

            // The journal calls the reversal the document's void.
            $this->assertSame(['Void of', $document->label(), true], array_values(array_intersect_key(app(EntrySources::class)->describe([$reversal])[$reversal->id], array_flip(['before', 'name', 'reversal']))), $what);
        }

        $this->assertSame($before, $this->balances('2027-05-31'));
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_the_entries_are_reversed_by_nothing_but_the_documents_own_void(): void
    {
        foreach ($this->oneOfEach() as $what => [$document]) {
            $refused = $this->assertRefusedFor([Reasons::ENTRY_FROM_DOCUMENT], fn () => app(Reversal::class)->reverse($document->entry_id, '2027-05-10'), $what);
            $this->assertStringContainsString('was posted by '.lcfirst($document->label()).', so it is corrected from the document: void it there.', $refused->refusals()[0]->sentence, $what);

            $void = $this->voidOf($document);
            $this->assertFalse(ExpenseVoids::isVoiding($document->entry_id), 'the permit ends with the void');
            $this->assertRefusedFor([Reasons::ENTRY_FROM_DOCUMENT], fn () => app(Reversal::class)->reverse($void->reversal_entry_id, '2027-05-10'), "{$what}: the void itself");
        }

        // A void that fails half way leaves no permit behind: the ledger refuses the reversal of an entry already reversed.
        $expense = $this->recordExpense($this->expenseForm(), 'half way');
        DB::table('ledger_entries')->insert([
            'number' => 'J-9901', 'entry_date' => '2027-05-10', 'kind' => 'reversal', 'source_type' => 'for_the_tests', 'source_id' => 9, 'source_event' => 'reversed', 'memo' => 'Not by a void',
            'reverses_entry_id' => $expense->entry_id, 'posted_at' => '2027-05-10 12:00:00', 'posted_by' => 1, 'fingerprint' => str_repeat('d', 64),
        ]);
        $this->assertRefusedFor([Reasons::ALREADY_REVERSED], fn () => $this->voidOf($expense));
        $this->assertFalse(ExpenseVoids::isVoiding($expense->entry_id));
    }

    public function test_every_refusal_writes_nothing_and_they_are_all_named_at_once(): void
    {
        foreach ($this->oneOfEach() as $what => [$document]) {
            $this->assertRefusedFor(['reason_required'], fn () => $this->voidOf($document, reason: '  '), "{$what}: no reason");
            $this->assertRefusedFor(['too_long'], fn () => $this->voidOf($document, reason: str_repeat('x', 501)), "{$what}: a long reason");
            $this->assertRefusedFor(['date_invalid'], fn () => $this->voidOf($document, 'soon'), "{$what}: not a date");
            $refused = $this->assertRefusedFor(['void_before_document_date'], fn () => $this->voidOf($document, '2027-05-09'), "{$what}: the day before");
            $this->assertSame("{$document->label()} is dated May 10, 2027. Date the void on or after it.", $refused->refusals()[0]->sentence);
            $refused = $this->assertRefusedFor(['reason_required', 'date_in_closed_books', 'void_before_document_date'], fn () => $this->voidOf($document, '2026-12-31', ''), "{$what}: all of it");
            $this->assertSame('The books are closed through December 31, 2026, so a void can\'t be dated December 31, 2026. Date it after December 31, 2026.', $refused->refusals()[1]->sentence);
        }
    }

    public function test_a_document_in_closed_books_is_voided_in_open_books_and_its_month_stays_as_it_was(): void
    {
        $documents = $this->oneOfEach();
        $may = $this->balances('2027-05-31');
        $this->travelTo('2027-06-08 12:00:00');
        app(Lock::class)->close('2027-05-31');

        foreach ($documents as $what => [$document]) {
            $this->assertRefusedFor(['date_in_closed_books'], fn () => $this->voidOf($document, '2027-05-31'), $what);
            // Today, when no date is given.
            $this->assertSame('2027-06-08', substr((string) $this->voidOf($document, null)->fresh()?->void_date, 0, 10), $what);
        }

        $this->assertSame($may, $this->balances('2027-05-31'), 'May is closed, and stays');
        $this->assertNotSame($may, $this->balances('2027-06-08'));
    }

    public function test_a_document_is_voided_once(): void
    {
        foreach ($this->oneOfEach() as $what => [$document]) {
            $first = $this->voidOf($document, '2027-05-11', 'Entered twice', "{$what} form");
            $before = $this->rowsWritten();

            foreach (['the same form' => ['2027-05-11', 'Entered twice', "{$what} form"], 'the same form, changed' => ['2027-05-12', 'Another', "{$what} form"], 'the same void, a new form' => ['2027-05-11', 'Entered twice', "{$what} new"]] as $sent => [$date, $reason, $key]) {
                $again = $this->voidOf($document, $date, $reason, $key);
                $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated], "{$what}: {$sent}");
            }

            foreach ([['2027-05-12', 'Entered twice'], ['2027-05-11', 'The wrong vendor']] as $index => [$date, $reason]) {
                $refused = $this->assertRefusedFor(['already_void'], fn () => $this->voidOf($document, $date, $reason, "{$what} other {$index}"), $what);
                $this->assertSame("It was voided already, on May 11, 2027 by {$first->reversal?->number}; a document is voided once.", $refused->refusals()[0]->sentence);
                $this->assertSame($first->reversal_entry_id, $refused->existing()?->id);
            }

            $this->assertSame($before, $this->rowsWritten(), $what);
        }
    }

    public function test_a_forms_key_belongs_to_one_document_of_one_kind(): void
    {
        // Expense 1 and Transfer 1 have the same id, so the kind must be looked at too.
        ['an expense' => [$expense], 'an expense with no vendor' => [$other], 'a transfer' => [$transfer]] = $this->oneOfEach();
        $this->assertSame($expense->id, $transfer->id);
        $this->voidOf($expense, key: 'form');

        foreach ([$other, $transfer] as $document) {
            try {
                $this->voidOf($document, key: 'form');
                $this->fail('the key of another document\'s void was taken');
            } catch (InvalidArgumentException $error) {
                $this->assertSame('That request key was used for the void of another document.', $error->getMessage());
            }
        }

        // The void of the one is not the void of the other.
        $this->assertTrue($this->voidOf($transfer, key: 'its own')->wasRecentlyCreated);
        $this->expectException(InvalidArgumentException::class);
        app(DocumentVoids::class)->refusals('expense', $other->id, '2027-05-10');
    }

    public function test_an_expense_a_refund_names_is_voided_only_once_the_refund_is(): void
    {
        $expense = $this->recordExpense($this->expenseForm(), 'charge');
        $part = $this->recordRefund($this->expenseForm(['amount_minor' => 1000, 'refunds_expense_id' => $expense->id]), 'part');
        $rest = $this->recordRefund($this->expenseForm(['amount_minor' => 4000, 'refunds_expense_id' => $expense->id]), 'rest');
        $this->recordRefund($this->expenseForm(), 'a rebate names nothing');

        $refused = $this->assertRefusedFor(['refund_names_expense', 'refund_names_expense'], fn () => $this->voidOf($expense));
        $this->assertSame("Refund {$part->id} (May 10, 2027, \$10.00) refunds Expense {$expense->id}. Void the refund first, then void the expense.", $refused->refusals()[0]->sentence);

        $this->voidOf($part);
        $this->assertSame(1000, app(VendorRefunds::class)->leftToRefund($expense));
        $this->assertRefusedFor(['refund_names_expense'], fn () => $this->voidOf($expense));
        $this->voidOf($rest);
        $this->assertTrue($this->voidOf($expense)->wasRecentlyCreated);

        // A void expense takes no refund, even one of what was given back.
        $form = $this->expenseForm(['refunds_expense_id' => $expense->id]);
        $this->assertRefusedFor(['refund_link_not_allowed'], fn () => $this->recordRefund($form, 'after'));
    }

    public function test_an_expenses_void_is_dated_on_or_after_the_void_of_its_refund(): void
    {
        $expense = $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-04']), 'charge');
        $early = $this->recordRefund($this->expenseForm(['expense_date' => '2027-05-05', 'amount_minor' => 1000, 'refunds_expense_id' => $expense->id]), 'early');
        $late = $this->recordRefund($this->expenseForm(['expense_date' => '2027-05-05', 'amount_minor' => 1000, 'refunds_expense_id' => $expense->id]), 'late');
        $this->voidOf($early, '2027-05-06');
        $this->voidOf($late, '2027-05-08');

        // Until May 8 a refund still stood against the expense.
        $refused = $this->assertRefusedFor(['void_before_refund_void'], fn () => $this->voidOf($expense, '2027-05-07'));
        $this->assertSame("A refund of Expense {$expense->id} was voided on May 8, 2027. Date the void on or after that.", $refused->refusals()[0]->sentence);

        $this->assertTrue($this->voidOf($expense, '2027-05-08')->wasRecentlyCreated);
    }

    public function test_void_and_copy_fills_the_form_and_the_copy_names_the_void_expense(): void
    {
        $lines = [['5010', 7000, 'Felts'], ['6050', -2000, null]];
        $wrong = $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-07', 'reference' => '88', 'memo' => 'Felts'], $lines), 'wrong');
        $rows = $this->rowsWritten();
        $made = app(ExpenseVoids::class)->voidAndCopy($wrong, '2027-05-10', 'The wrong account', md5('void'));

        $this->assertSame($rows['expenses'], $this->rowsWritten()['expenses'], 'the copy is not recorded until its form is');
        $this->assertEquals($this->expenseForm(['copied_from_expense_id' => $wrong->id, 'expense_date' => '2027-05-07', 'reference' => '88', 'memo' => 'Felts'], $lines), $made->form);

        // Asked for again, the same void and the same form.
        $again = app(ExpenseVoids::class)->voidAndCopy($wrong->id, '2027-05-10', 'The wrong account', md5('void'));
        $this->assertSame([$made->void->id, $made->form], [$again->void->id, $again->form]);

        $copy = app(Expenses::class)->record(['lines' => [['account_id' => $this->accountId('1500'), 'amount_minor' => 5000]]] + $made->form, md5('copy'));
        $this->assertSame([$wrong->id, $wrong->id + 1, '2027-05-07'], [$copy->fresh()?->copied_from_expense_id, $copy->id, substr((string) $copy->fresh()?->expense_date, 0, 10)]);
        $this->assertSame("Expense {$copy->id}, Keyline Parts Supply, card 88", $this->entryOf($copy)->memo, 'an expense like any other');
        $this->assertSame($wrong->id, HistoryEntry::query()->where('action', Action::EXPENSE_RECORDED)->where('subject_id', $copy->id)->sole()->new_values['copied_from_expense_id']);

        // The copy can be wrong too.
        $second = app(ExpenseVoids::class)->voidAndCopy($copy, null, 'Still wrong', md5('void the copy'));
        $this->assertSame($copy->id, $second->form['copied_from_expense_id']);
    }

    public function test_a_copy_is_dated_today_when_the_expenses_date_is_closed(): void
    {
        $wrong = $this->recordExpense($this->expenseForm(), 'wrong');
        $this->travelTo('2027-06-08 12:00:00');
        $this->assertSame('2027-05-10', app(ExpenseVoids::class)->copyForm($wrong)['expense_date']);
        app(Lock::class)->close('2027-05-31');
        $this->assertSame('2027-06-08', app(ExpenseVoids::class)->voidAndCopy($wrong, null, 'Personal', md5('void'))->form['expense_date']);
    }

    public function test_a_void_and_copy_that_is_refused_gives_no_form_and_only_an_expense_is_copied(): void
    {
        ['an expense' => [$expense], 'a refund' => [$refund], 'a tax payment' => [$tax]] = $this->oneOfEach();
        $this->assertRefusedFor(['reason_required'], fn () => app(ExpenseVoids::class)->voidAndCopy($expense, null, '', md5('void')));

        foreach ([$refund, $tax] as $document) {
            $before = $this->rowsWritten();

            try {
                app(ExpenseVoids::class)->voidAndCopy($document, null, 'Wrong', md5('void'));
                $this->fail("{$document->label()} was copied");
            } catch (InvalidArgumentException $error) {
                $this->assertStringContainsString("{$document->label()} is not an expense", $error->getMessage());
                $this->assertSame($before, $this->rowsWritten(), 'and it was not voided');
            }
        }
    }

    public function test_a_copy_names_only_an_expense_that_is_void(): void
    {
        ['an expense' => [$standing], 'a refund' => [$refund]] = $this->oneOfEach();
        $this->voidOf($refund);

        foreach (['stands' => [$standing->id, 'is not void, so both would count'], 'a refund' => [$refund->id, 'is not an expense'], 'nothing' => [999999, 'does not exist'], 'not an id' => ['the last', 'does not exist']] as $what => [$id, $words]) {
            $form = $this->expenseForm(['copied_from_expense_id' => $id]);
            $refused = $this->assertRefusedFor(['copy_link_not_allowed'], fn () => $this->recordExpense($form, $what), $what);
            $this->assertStringContainsString($words, $refused->refusals()[0]->sentence, $what);
        }
    }

    public function test_a_later_versions_rule_is_asked_with_the_rest(): void
    {
        $asked = [];
        app(VoidChecks::class)->register(new class($asked) implements VoidCheck
        {
            /** @param list<array{0: string, 1: int, 2: string, 3: bool}> $asked */
            public function __construct(private array &$asked) {}

            public function check(string $documentType, int $documentId, string $date, bool $locked): array
            {
                $this->asked[] = [$documentType, $documentId, $date, $locked];

                return $documentType === 'transfer' ? [Refusal::of(Reasons::DRAFT_POSTED, 'Matched to a statement.')] : [];
            }
        });

        ['an expense' => [$expense], 'a transfer' => [$transfer]] = $this->oneOfEach();
        $this->assertTrue($this->voidOf($expense)->wasRecentlyCreated);
        $this->assertRefusedFor(['reason_required', 'draft_posted'], fn () => $this->voidOf($transfer, reason: ''));
        $this->assertSame([['expense', $expense->id, '2027-05-10', true], ['transfer', $transfer->id, '2027-05-10', true]], $asked);
        $this->assertSame(1, DocumentVoid::query()->whereIn('document_type', ['expense', 'transfer'])->count());
    }
}
