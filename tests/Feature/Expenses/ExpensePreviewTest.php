<?php

namespace Tests\Feature\Expenses;

use App\Contacts\Contacts;
use App\Expenses\ExpenseFilter;
use App\Expenses\ExpenseList;
use App\Expenses\Expenses;
use App\Expenses\ExpenseVoids;
use App\Expenses\SalesTaxPayments;
use App\Expenses\Transfers;
use App\Expenses\VendorRefunds;
use App\Http\Expenses\ExpenseWords;
use App\Ledger\LineInput;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\LedgerAccount;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsExpenses;
use Tests\TestCase;

/**
 * What the expense pages ask the services before anything is written:
 * preview() of an expense, a refund, a sales tax payment and a transfer (the
 * refusals, and the lines the entry would hold),
 * ExpenseVoids::refusalsOn() and ExpenseList::voidedLater(). Each says what the
 * write itself then says or posts, and writes nothing. And every reason a
 * service can refuse with has words on the page it belongs to.
 */
class ExpensePreviewTest extends TestCase
{
    use RecordsExpenses;
    use RunsOnEngines;

    /** @return list<array{0: string, 1: string, 2: int|null}> */
    private static function said(array $refusals): array
    {
        return array_map(static fn (Refusal $refusal): array => [$refusal->reason, $refusal->sentence, $refusal->line], $refusals);
    }

    public function test_a_preview_refuses_and_posts_exactly_what_recording_does(): void
    {
        $this->startExpenseBooks();
        $retired = app(Contacts::class)->create(['name' => 'Oldfield Supply', 'is_vendor' => true]);
        app(Contacts::class)->retire($retired);
        $forms = [
            'one line' => $this->expenseForm(),
            'a split with a minus and no vendor' => $this->expenseForm(['contact_id' => null, 'account_id' => $this->accountId('1010'), 'amount_minor' => 12500], [['1500', 14000, 'A tool'], ['5010', -1500, 'A core']]),
            'today, when no date is given' => array_diff_key($this->expenseForm(), ['expense_date' => 0]),
            'nothing' => [],
            'closed' => $this->expenseForm(['expense_date' => '2026-12-31', 'contact_id' => $retired->id]),
            'a cent short' => $this->expenseForm(['amount_minor' => 5000], [['5010', 4999]]),
            'every line wrong' => $this->expenseForm(['contact_id' => null, 'account_id' => $this->accountId('6040'), 'method' => 'barter', 'reference' => str_repeat('r', 101)], [['2100', 0], [null, null, str_repeat('m', 256)], ['1010', 5000]]),
            'a copy of nothing' => $this->expenseForm(['copied_from_expense_id' => 77]),
        ];
        $recorded = 0;

        foreach ($forms as $what => $form) {
            $before = $this->rowsWritten();
            $preview = app(Expenses::class)->preview($form);
            $this->assertSame($before, $this->rowsWritten(), "{$what}: a preview writes nothing");

            try {
                $expense = $this->recordExpense($form, $what);
            } catch (Refused $refused) {
                $this->assertSame(self::said($refused->refusals()), self::said($preview['refusals']), $what);
                $this->assertSame([], $preview['lines'], $what);

                continue;
            }

            $this->assertSame([], $preview['refusals'], $what);
            $codes = LedgerAccount::query()->pluck('code', 'id');
            $this->assertSame($this->postedLines($expense->entry_id), array_map(static fn (LineInput $line): array => [(string) $codes[$line->account], $line->amountMinor, $line->contactId, $line->memo], $preview['lines']), $what);
            $recorded++;
        }

        $this->assertSame(3, $recorded);

        // A date that is not one is said with the rest, not instead of it.
        $this->assertSame([Reasons::DATE_INVALID, Reasons::AMOUNT_NOT_ABOVE_ZERO], array_slice(array_column(self::said(app(Expenses::class)->preview($this->expenseForm(['expense_date' => 'soon', 'amount_minor' => 0]))['refusals']), 0), 0, 2));
    }

    public function test_a_refund_a_tax_payment_and_a_transfer_are_previewed_as_they_are_recorded(): void
    {
        $this->startExpenseBooks();
        $this->collectTax(504, '2027-05-01', 1);
        $expense = $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-05']), 'the expense');
        $void = $this->recordExpense($this->expenseForm(), 'void');
        $this->voidOf($void);
        $refund = fn (array $fields, ?array $lines = null): array => $this->expenseForm($fields + ['refunds_expense_id' => $expense->id], $lines);
        $kinds = [
            [VendorRefunds::class, 'expense_date', [
                'linked' => $refund(['amount_minor' => 1000]),
                'on its own' => $this->expenseForm(['amount_minor' => 700], [['5010', 500, 'Felts'], ['1500', 200]]),
                'more than is left' => $refund(['amount_minor' => 4001]),
                'before the expense' => $refund(['expense_date' => '2027-05-04', 'amount_minor' => 1]),
                'of a void expense' => $this->expenseForm(['refunds_expense_id' => $void->id]),
                'no vendor' => $refund(['contact_id' => null, 'amount_minor' => 1]),
                'nothing' => [],
            ], 2],
            [SalesTaxPayments::class, 'expense_date', [
                'all of the tax and a penalty' => $this->taxForm([], [['6050', 165, 'Penalty']]),
                'only another line' => $this->taxForm(['tax_paid_over_minor' => null], [['6050', 165]]),
                'more than is held' => $this->taxForm(['tax_paid_over_minor' => 505]),
                'before the tax was collected' => $this->taxForm(['expense_date' => '2027-04-30']),
                'a period that ends before it starts' => $this->taxForm(['tax_from' => '2027-04-01']),
                'nothing' => [],
            ], 2],
            [Transfers::class, 'transfer_date', [
                'to the card' => $this->transferForm(),
                'to itself' => $this->transferForm(['to_account_id' => $this->accountId('1010')]),
                'from no account' => $this->transferForm(['from_account_id' => null, 'amount_minor' => 0, 'memo' => str_repeat('m', 501)]),
                'closed' => $this->transferForm(['transfer_date' => '2026-12-31']),
                'nothing' => [],
            ], 1],
        ];

        foreach ($kinds as [$class, $dated, $forms, $works]) {
            $service = app($class);
            $recorded = 0;

            foreach ($forms as $what => $form) {
                $what = class_basename($class).", {$what}";
                $before = $this->rowsWritten();
                $preview = $service->preview($form);
                $this->assertSame($before, $this->rowsWritten(), "{$what}: a preview writes nothing");

                try {
                    $document = $service->record($form, md5($what));
                } catch (Refused $refused) {
                    $this->assertSame([self::said($refused->refusals()), []], [self::said($preview['refusals']), $preview['lines']], $what);
                    $this->assertSame([self::said($refused->refusals()), []], [self::said($preview['refusals']), $preview['lines']], $what);

                    continue;
                }

                $this->assertSame([], $preview['refusals'], $what);
                $codes = LedgerAccount::query()->pluck('code', 'id');
                $this->assertSame($this->postedLines($document->entry_id), array_map(static fn (LineInput $line): array => [(string) $codes[$line->account], $line->amountMinor, $line->contactId, $line->memo], $preview['lines']), $what);
                $recorded++;
            }

            $this->assertSame($works, $recorded, $class);
            $said = array_column(self::said($service->preview([$dated => 'soon'] + reset($forms))['refusals']), 0);
            $this->assertContains(Reasons::DATE_INVALID, $said, $class);
            $this->assertNotContains(Reasons::REFUND_BEFORE_EXPENSE, $said);
        }
    }

    public function test_the_refusals_of_a_transfers_void_asked_beforehand_are_those_of_the_void(): void
    {
        $this->startExpenseBooks();
        $voids = app(ExpenseVoids::class);
        // An expense of the same number, void already: a transfer is not taken for it.
        $this->voidOf($this->recordExpense($this->expenseForm(), 'an expense'));
        $transfer = $this->recordTransfer($this->transferForm(), 'a transfer');

        foreach ([['2026-12-31', ''], ['2027-05-09', 'Early']] as [$date, $reason]) {
            $said = self::said($voids->refusalsOn($transfer, $date, $reason));
            $this->assertNotSame([], $said);

            try {
                $voids->voidTransfer($transfer, $date, $reason, md5($date));
                $this->fail('it can\'t be voided then');
            } catch (Refused $refused) {
                $this->assertSame(self::said($refused->refusals()), $said, $date);
            }
        }

        $this->assertSame([], $voids->refusalsOn($transfer, '2027-05-10', 'Wrong'));
        $this->voidOf($transfer);
        $this->assertSame([Reasons::ALREADY_VOID], array_column(self::said($voids->refusalsOn($transfer, '2027-05-10', 'Again')), 0));
    }

    public function test_the_refusals_of_a_void_asked_beforehand_are_those_of_the_void(): void
    {
        $this->startExpenseBooks();
        $voids = app(ExpenseVoids::class);
        $expense = $this->recordExpense($this->expenseForm(), 'the expense');
        $refund = $this->recordRefund($this->expenseForm(['amount_minor' => 1000, 'refunds_expense_id' => $expense->id]), 'its refund');

        foreach ([['2027-05-10', 'A reason'], ['2026-12-31', ''], ['2027-05-09', str_repeat('x', 501)]] as [$date, $reason]) {
            $before = $this->rowsWritten();
            $said = self::said($voids->refusalsOn($expense, $date, $reason));
            $this->assertSame($before, $this->rowsWritten());

            try {
                $voids->voidExpense($expense, $date, $reason, md5($date));
                $this->fail('a refund stands in the way');
            } catch (Refused $refused) {
                $this->assertSame(self::said($refused->refusals()), $said, $date);
            }
        }

        $this->assertSame([Reasons::REFUND_NAMES_EXPENSE], array_column(self::said($voids->refusalsOn($expense, '2027-05-10')), 0), 'with no reason given, it is not asked about');
        $this->assertSame([], $voids->refusalsOn($refund, '2027-05-10', 'Wrong'));
        $this->voidOf($refund, '2027-05-12');
        $this->assertSame([Reasons::VOID_BEFORE_REFUND_VOID], array_column(self::said($voids->refusalsOn($expense, '2027-05-11', 'Wrong')), 0));
        $this->voidOf($expense, '2027-05-12');
        $this->assertSame([Reasons::ALREADY_VOID], array_column(self::said($voids->refusalsOn($expense, '2027-05-12', 'Entered twice')), 0));
    }

    public function test_the_documents_voided_after_a_lists_dates_are_named_with_their_reversal(): void
    {
        $this->startExpenseBooks();
        $later = $this->recordExpense($this->expenseForm(), 'voided later');
        $this->voidOf($this->recordExpense($this->expenseForm(), 'voided in the month'), '2027-05-31');
        $void = $this->voidOf($later, '2027-06-01');
        $this->recordExpense($this->expenseForm(), 'standing');
        $list = app(ExpenseList::class);
        $found = $list->voidedLater(new ExpenseFilter('2027-05-01', '2027-05-31'));
        $this->assertSame([[$later->id, '2027-06-01', $void->reversal_entry_id]], array_map(static fn (array $row): array => [$row['id'], $row['void_date'], $row['entry_id']], $found));
        $this->assertSame([], $list->voidedLater(new ExpenseFilter('2027-05-01', '2027-06-01')));
        $this->assertSame([], $list->voidedLater(new ExpenseFilter));
        $this->assertSame([], $list->voidedLater(new ExpenseFilter('2027-05-01', '2027-05-31', lineAccountId: $this->accountId('6040'))));
    }

    public function test_every_reason_an_expense_or_its_void_is_refused_for_has_its_words_and_place(): void
    {
        // The reasons as the services' own code names them, so a new one fails here until it has a place.
        $named = static function (string ...$classes): array {
            $reasons = [];

            foreach ($classes as $class) {
                preg_match_all('/Reasons::([A-Z_]+)/', (string) file_get_contents(app_path("Expenses/{$class}.php")), $found);
                array_push($reasons, ...array_map(static fn (string $name): string => constant(Reasons::class."::{$name}"), $found[1]));
            }

            return array_values(array_unique($reasons));
        };
        $receipts = $named('ReceiptFiles', 'Receipts');
        $form = array_diff([...$named('Expenses', 'VendorRefunds', 'SalesTaxPayments', 'ExpenseForms', 'ExpenseAccounts'), ...$receipts], [Reasons::RECEIPT_ALREADY_REMOVED, Reasons::RECEIPT_NO_DOCUMENT]);
        $this->assertGreaterThan(25, count($form));
        $this->assertSame([], array_values(array_diff([...$form, Reasons::DATE_INVALID], array_keys(ExpenseWords::FORM))), 'a reason an expense, a refund or a tax payment is refused for has no place on the form');
        // The two other reasons are about taking one off (its own page) and a copy's receipts (the form's).
        $this->assertSame([], array_values(array_diff($receipts, array_keys(ExpenseWords::RECEIPT), [Reasons::RECEIPT_ALREADY_REMOVED, Reasons::TOO_LONG, Reasons::RECEIPT_NOT_AVAILABLE])), 'a reason a file is refused for has no short words');
        $transfer = [...$named('Transfers'), Reasons::DATE_INVALID, Reasons::DATE_IN_CLOSED_BOOKS, Reasons::BEFORE_BOOKS_START, Reasons::AMOUNT_NOT_ABOVE_ZERO, Reasons::AMOUNT_TOO_LARGE, Reasons::TOO_LONG];
        $this->assertSame([], array_values(array_diff($transfer, array_keys(ExpenseWords::TRANSFER))), 'a reason a transfer is refused for has no place on its form');
        $void = $named('ExpenseVoids', 'VoidChecks');
        $this->assertGreaterThan(5, count($void));
        $this->assertSame([], array_values(array_diff([...$void, Reasons::DATE_INVALID], array_keys(ExpenseWords::VOID))), 'a reason a void is refused for has no place on its form');
    }
}
