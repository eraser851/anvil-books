<?php

namespace Tests\Feature\Banking;

use App\Banking\BankImports;
use App\Banking\DepositReading;
use App\Banking\Deposits;
use App\Banking\ImportTicks;
use App\Banking\UndepositedFunds;
use App\Expenses\ExpenseAccounts;
use App\History\Action;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\DocumentVoids;
use App\Ledger\ChartOfAccounts;
use App\Ledger\EntrySources;
use App\Ledger\Lock;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\DepositLine;
use App\Models\HistoryEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesDeposits;
use Tests\TestCase;

/**
 * Undeposited funds and deposits (App\Banking\Deposits): a customer's payment
 * received into undeposited funds and nothing else let near it; deposits of
 * payments and other lines, what each posts and writes, every refusal, the
 * same form twice; voids of a deposit and of a payment, and what each frees.
 */
class DepositsTest extends TestCase
{
    use MakesDeposits;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
    }

    private function undeposited(string $on = '2027-05-10'): int
    {
        return $this->booksOn('1050', $on);
    }

    // Undeposited funds.

    public function test_a_payment_goes_into_undeposited_funds_when_it_is_named_and_waits_there(): void
    {
        $payment = $this->payment(35000);
        $this->assertSame([['1050', 35000, null, null], ['1200', -35000, $payment->contact_id, null]], $this->postedLines($payment->entry_id));
        $this->assertSame(35000, $this->undeposited());
        $this->assertSame([$payment->id], array_map(static fn (array $row): int => $row['payment']->id, app(UndepositedFunds::class)->waiting()));

        // Into a bank account, as before; a card is still no place for a customer's payment.
        $this->assertSame(['1010', 100], array_slice($this->postedLines($this->payment(100, code: '1010')->entry_id)[0], 0, 2));
        $this->assertChangesNothing(['account_not_bank'], fn () => $this->payment(code: '2010'));
        $this->assertChangesNothing(['account_not_bank'], fn () => $this->payment(code: '4010'));
        $this->assertTheBooksHold();
    }

    /** @return array<string, array{Closure(self): mixed, string}> every other place that takes a money account */
    public static function otherPlaces(): array
    {
        $undeposited = static fn (self $test): int => $test->accountId('1050');

        return [
            'a customer refund' => [static function (self $test) use ($undeposited): void {
                app(CustomerRefunds::class)->pay((int) Contact::query()->where('name', 'Westbrook Community Choir')->value('id'), ['refund_date' => '2027-05-10', 'amount_minor' => 100, 'account_id' => $undeposited($test), 'method' => 'check'], md5('refund'));
            }, 'account_not_bank'],
            'an expense' => [static fn (self $test) => $test->recordExpense($test->expenseForm(['account_id' => $undeposited($test)]), 'expense'), 'account_not_money'],
            'a line of an expense' => [static fn (self $test) => $test->recordExpense($test->expenseForm([], [['1050', 5000]]), 'expense'), 'account_not_allowed_on_expense'],
            'a vendor refund' => [static fn (self $test) => $test->recordRefund($test->expenseForm(['account_id' => $undeposited($test)]), 'refund'), 'account_not_money'],
            'a sales tax payment' => [static fn (self $test) => $test->recordTaxPayment($test->taxForm(['account_id' => $undeposited($test), 'tax_paid_over_minor' => 0], [['6030', 100]]), 'tax'), 'account_not_money'],
            'a transfer from it' => [static fn (self $test) => $test->recordTransfer($test->transferForm(['from_account_id' => $undeposited($test)]), 'transfer'), 'account_not_money'],
            'a transfer to it' => [static fn (self $test) => $test->recordTransfer($test->transferForm(['to_account_id' => $undeposited($test)]), 'transfer'), 'account_not_money'],
            'a bank start' => [static fn (self $test) => $test->giveStart($test->startForm([], '1050')), 'account_not_money'],
            'a statement file' => [static fn (self $test) => $test->importFile('1050', $test->csvFile([['2027-05-05', 100, 'DEPOSIT']])), 'account_not_money'],
            'typed bank lines' => [static fn (self $test) => app(BankImports::class)->type($undeposited($test), [['date' => '2027-05-05', 'description' => 'DEPOSIT', 'amount_minor' => 100]], new ImportTicks, md5('typed')), 'account_not_money'],
            'a match' => [static fn (self $test) => $test->makeMatch($test->matchForm([], [$test->moneyLine('2027-05-05', 100, '1050'), $test->moneyLine('2027-05-05', -100, '1050')], '1050') + ['reason' => 'Nothing']), 'account_not_money'],
            'the account of a deposit' => [static fn (self $test) => $test->deposit($test->depositForm([$test->payment()], [], ['account_id' => $undeposited($test)])), 'account_not_money'],
            'another line of a deposit' => [static fn (self $test) => $test->deposit($test->depositForm([], [['1050', 100]])), 'account_not_allowed_on_expense'],
        ];
    }

    /** @param Closure(self): mixed $write */
    #[DataProvider('otherPlaces')]
    public function test_every_other_place_still_refuses_undeposited_funds(Closure $write, string $reason): void
    {
        // Money and credit enough for each of them.
        $this->payment(50000);
        $before = $this->undeposited();

        try {
            $write($this);
            $this->fail('It was not refused.');
        } catch (Refused $refused) {
            $this->assertContains($reason, $refused->reasons());
        }

        $this->assertContains($this->undeposited() - $before, [0, 10000], 'only the payment the case itself received');
        $this->assertSame([0, 0, 0, 0, 0], array_map(static fn (string $table): int => DB::table($table)->count(), ['customer_refunds', 'transfers', 'bank_starts', 'bank_lines', 'deposits']));
        $this->assertSame(0, DB::table('expenses')->count());
    }

    public function test_the_account_is_the_one_with_the_role_and_not_a_bank_account_with_it(): void
    {
        // The role moves only while nothing waits (UndepositedFundsTest has the refusal).
        $chart = app(ChartOfAccounts::class);
        $drawer = $chart->create(['code' => '1055', 'name' => 'Cash drawer', 'type' => 'asset', 'subtype' => 'bank']);
        $chart->change($drawer, ['role' => 'undeposited_funds']);

        // Money received into a bank account is in the bank already.
        $received = $this->payment(500, code: '1055');
        $this->assertNull(app(UndepositedFunds::class)->account());
        $this->assertSame([], app(UndepositedFunds::class)->waiting());
        $this->assertChangesNothing(['deposit_payment_not_undeposited'], fn () => $this->deposit($this->depositForm([$received])));
        $this->assertChangesNothing(['account_not_bank'], fn () => $this->payment());

        // The role back with 1050, a payment received into it waits, and the one in the drawer still does not.
        $chart->change($this->accountId('1050'), ['role' => 'undeposited_funds']);
        $payment = $this->payment();
        $this->assertSame([$payment->id], array_map(static fn (array $row): int => $row['payment']->id, app(UndepositedFunds::class)->waiting()));
    }

    // Deposits.

    public function test_a_deposit_of_payments_less_a_fee(): void
    {
        [$one, $two, $left] = [$this->payment(35000), $this->payment(19856, '2027-05-04'), $this->payment(700)];
        // The form's order is not the payments': their lines are in the order of their ids.
        $deposit = $this->deposit($this->depositForm([$two, $one], [['6030', -250, ' Counting fee '], ['8010', 5]], ['memo' => ' Branch on Elm ']), 'form');

        $this->assertTrue($deposit->wasRecentlyCreated);
        $deposit = Deposit::query()->findOrFail($deposit->id);
        $this->assertSame(['deposit', $this->accountId('1010'), 54611, 'Branch on Elm', null, md5('form'), 1], array_values($deposit->only(['kind', 'account_id', 'amount_minor', 'memo', 'returned_payment_id', 'request_key', 'recorded_by'])));
        $this->assertSame([
            [1, $one->id, '1050', 35000, null], [2, $two->id, '1050', 19856, null], [3, null, '6030', -250, 'Counting fee'], [4, null, '8010', 5, null],
        ], $deposit->lines()->with('account')->get()->map(static fn (DepositLine $line): array => [$line->line_no, $line->customer_payment_id, $line->account?->code, $line->amount_minor, $line->memo])->all());

        $entry = $deposit->entry;
        $this->assertSame(['deposit', 'deposit', $deposit->id, 'made', 'Deposit 1, 1010 Checking'], [$entry->kind, $entry->source_type, $entry->source_id, $entry->source_event, $entry->memo]);
        $this->assertStringStartsWith('J-', $entry->number);
        $this->assertSame('2027-05-05', substr((string) $entry->entry_date, 0, 10));
        $this->assertSame([['1010', 54611, null, null], ['1050', -35000, null, null], ['1050', -19856, null, null], ['6030', 250, null, 'Counting fee'], ['8010', -5, null, null]], $this->postedLines($entry->id));

        $this->assertSame([55556, 700], [$this->undeposited('2027-05-04'), $this->undeposited('2027-05-05')]);
        $this->assertSame([$left->id], array_map(static fn (array $row): int => $row['payment']->id, app(UndepositedFunds::class)->waiting()));

        $history = HistoryEntry::query()->where('action', Action::DEPOSIT_RECORDED)->sole();
        $this->assertSame(['deposit', $deposit->id], [$history->subject_type, (int) $history->subject_id]);
        $this->assertSame(2, HistoryEntry::query()->where('batch', $history->batch)->count(), 'the entry\'s line shares its batch');

        $read = app(DepositReading::class)->read($deposit);
        $this->assertSame([[$one->id, 'Westbrook Community Choir'], [$two->id, 'Westbrook Community Choir']], array_map(static fn (array $row): array => [$row['line']->customer_payment_id, $row['customer']], $read['payments']));
        $this->assertSame([-250, 5], array_map(static fn (DepositLine $line): int => $line->amount_minor, $read['lines']));
        $this->assertSame([null, []], [$read['void'], $read['returned']]);

        $described = app(EntrySources::class)->describe([$entry])[$entry->id];
        $this->assertSame(['', 'Deposit 1', null], [$described['before'], $described['name'], $described['url']]);
        $this->assertStringContainsString('PASS: 1 deposit and 0 returned payments checked; each agrees with its entry line for line, and no payment is in two deposits.', $this->assertTheBooksHold());
    }

    public function test_a_deposit_with_no_payment_into_savings_or_onto_the_card(): void
    {
        $interest = $this->deposit($this->depositForm([], [['8010', 115, 'Savings interest']], ['account_id' => $this->accountId('1020'), 'deposit_date' => null]));
        $this->assertSame([['1020', 115, null, null], ['8010', -115, null, 'Savings interest']], $this->postedLines($interest->entry_id));
        $this->assertSame('2027-05-10', substr((string) $interest->deposit_date, 0, 10), 'today when no date is given');

        $card = $this->deposit($this->depositForm([$this->payment(900)], [], ['account_id' => $this->accountId('2010')]));
        $this->assertSame(['2010', 900], array_slice($this->postedLines($card->entry_id)[0], 0, 2), 'a card is a bank account in the plan\'s words');
        $this->assertTheBooksHold();
    }

    public function test_the_same_form_twice_makes_one_deposit(): void
    {
        $payment = $this->payment();
        $first = $this->deposit($this->depositForm([$payment]), 'form');
        $before = $this->digestOfTheBank();
        $again = $this->deposit($this->depositForm([$payment]), 'form');
        $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated]);
        // Whatever the second one says, and also once the deposit is void.
        $this->assertSame($first->id, $this->deposit($this->depositForm([], [['8010', 5]]), 'form')->id);
        $this->assertSame($before, $this->digestOfTheBank());
        $this->voidDeposit($first);
        $before = $this->digestOfTheBank();
        $this->assertSame($first->id, $this->deposit($this->depositForm([$payment]), 'form')->id);
        $this->assertSame($before, $this->digestOfTheBank());
    }

    /** @return array<string, array{list<string>, Closure(self, CustomerPayment): array<string, mixed>, string}> the reasons, the form, words of the sentence */
    public static function refusedForms(): array
    {
        return [
            'nothing in it' => [['deposit_empty'], static fn (self $test): array => $test->depositForm([]), 'Choose at least one payment'],
            'no account' => [['account_not_money'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [], ['account_id' => null]), 'the money went into'],
            'an income account' => [['account_not_money'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [], ['account_id' => $test->accountId('4010')]), 'bank or card account'],
            'closed books' => [['date_in_closed_books', 'deposit_before_payment'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [], ['deposit_date' => '2026-12-31']), 'closed through December 31, 2026'],
            'before the payment' => [['deposit_before_payment'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [], ['deposit_date' => '2027-05-02']), 'was received on May 3, 2027'],
            'no such payment' => [['deposit_payment_unknown'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p, 999]), 'There is no payment 999'],
            'not an id' => [['deposit_payment_unknown'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p, 'the last']), 'does not exist'],
            'a payment twice' => [['deposit_payment_twice'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p, $p->id]), 'given twice'],
            'a payment straight into checking' => [['deposit_payment_not_undeposited'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p, $test->payment(100, code: '1010')]), 'was received into 1010 Checking'],
            'fees over the payments' => [['amount_not_above_zero'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [['6030', -10001]]), 'comes to −$0.01'],
            'a total of nothing' => [['amount_not_above_zero'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [['6030', -10000]]), '$0.00'],
            'too much together' => [['amount_too_large'], static fn (self $test): array => $test->depositForm([], [['8010', 99_999_999_999_999], ['8010', 1]]), 'too large'],
            'a line of zero' => [['zero_line'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [['6030', 0]]), ''],
            'a line with no amount' => [['amount_invalid'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [['6030', null]]), 'Line 1'],
            'a line on no account' => [['unknown_account'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [[null, 5]]), ''],
            'a line on another bank account' => [['account_not_allowed_on_expense'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [['1020', -5000]]), 'Use Transfer'],
            'a line on receivables' => [['account_not_allowed_on_expense'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [['1200', 5]]), 'only through invoicing'],
            'a line on payables' => [['payables_needs_vendor'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [['2100', 5]]), 'a deposit names none'],
            'a line\'s memo too long' => [['too_long'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [['6030', -5, str_repeat('m', 256)]]), 'at most 255'],
            'the memo too long' => [['too_long'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [], ['memo' => str_repeat('m', 501)]), 'at most 500'],
            'too many lines' => [['too_many_lines'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], array_fill(0, 101, ['6030', -1])), ''],
            'too many payments' => [['too_many_deposit_payments'], static fn (self $test): array => $test->depositForm(range(1, 501)), 'at most 500'],
            'no date' => [['date_invalid'], static fn (self $test, CustomerPayment $p): array => $test->depositForm([$p], [], ['deposit_date' => '2027-02-30']), ''],
            'several at once' => [['account_not_money', 'deposit_payment_unknown', 'zero_line', 'too_long'], static fn (self $test): array => $test->depositForm([999], [['6030', 0]], ['account_id' => null, 'memo' => str_repeat('m', 501)]), ''],
        ];
    }

    /**
     * @param  list<string>  $reasons
     * @param  Closure(self, CustomerPayment): array<string, mixed>  $form
     */
    #[DataProvider('refusedForms')]
    public function test_a_deposit_is_refused_and_changes_nothing(array $reasons, Closure $form, string $says): void
    {
        $form = $form($this, $this->payment());
        $this->assertChangesNothing($reasons, fn () => $this->deposit($form), $says);
    }

    /** R17: an account goes on another line of a deposit exactly when it goes on a line of an expense with no vendor. */
    public function test_the_other_lines_accounts_are_exactly_an_expenses(): void
    {
        app(ChartOfAccounts::class)->retire(app(ChartOfAccounts::class)->create(['code' => '6999', 'name' => 'Old costs', 'type' => 'expense', 'subtype' => 'expense']));
        $taken = 0;

        foreach (LedgerAccount::query()->orderBy('code')->get() as $account) {
            $refusals = [...ExpenseAccounts::refusals($account), ...($account->role === 'payables' ? [Refusal::of('payables_needs_vendor')] : [])];
            $form = $this->depositForm([], [[$account->code, 100]]);

            if ($refusals === []) {
                $this->deposit($form);
                $taken++;
            } else {
                $this->assertChangesNothing(array_column($refusals, 'reason'), fn () => $this->deposit($form));
            }
        }

        $this->assertGreaterThan(20, $taken);
        $this->assertTheBooksHold();
    }

    public function test_a_payment_is_in_one_standing_deposit(): void
    {
        [$payment, $other] = [$this->payment(), $this->payment(300)];
        $first = $this->deposit($this->depositForm([$payment]));
        $this->assertChangesNothing(['payment_in_deposit'], fn () => $this->deposit($this->depositForm([$payment, $other])), 'is in deposit 1 already');

        // Free again once the deposit is void, from that day on.
        $this->voidDeposit($first, '2027-05-08');
        $this->assertSame([10300, 300, 300, 10300], array_map($this->undeposited(...), ['2027-05-04', '2027-05-05', '2027-05-07', '2027-05-08']));
        $this->assertChangesNothing(['deposit_before_deposit_void'], fn () => $this->deposit($this->depositForm([$payment], [], ['deposit_date' => '2027-05-07'])), 'was voided on May 8, 2027');
        $this->assertSame(2, $this->deposit($this->depositForm([$payment], [], ['deposit_date' => '2027-05-08']))->id);
        $this->assertTheBooksHold();
    }

    public function test_a_void_payment_is_not_deposited(): void
    {
        $payment = $this->payment();
        $this->voidPayment($payment, '2027-05-04');
        $this->assertSame(0, $this->undeposited());
        $this->assertChangesNothing(['deposit_payment_void'], fn () => $this->deposit($this->depositForm([$payment])), 'was voided on May 4, 2027');
    }

    // Voids.

    public function test_a_deposit_is_voided_whole_and_its_payments_wait_again(): void
    {
        [$one, $two] = [$this->payment(35000), $this->payment(19856)];
        $deposit = $this->deposit($this->depositForm([$one, $two], [['6030', -250, 'Fee']]));
        $void = $this->voidDeposit($deposit, null, ' Counted wrong ', 'void');

        $this->assertSame(['deposit', $deposit->id, 'Counted wrong', md5('void')], array_values($void->only(['document_type', 'document_id', 'reason', 'request_key'])));
        $this->assertSame('2027-05-10', substr((string) $void->void_date, 0, 10));
        $reversal = $void->reversal;
        $this->assertSame([$deposit->entry_id, 'Void of Deposit 1: Counted wrong'], [$reversal->reverses_entry_id, $reversal->memo]);
        $this->assertSame([['1010', -54606, null, null], ['1050', 35000, null, null], ['1050', 19856, null, null], ['6030', -250, null, 'Fee']], $this->postedLines($reversal->id));
        $this->assertSame([0, 54856], [$this->undeposited('2027-05-09'), $this->undeposited()]);
        $this->assertSame([$one->id, $two->id], array_map(static fn (array $row): int => $row['payment']->id, app(UndepositedFunds::class)->waiting()));
        $this->assertSame($void->id, app(DepositReading::class)->read($deposit)['void']?->id);
        $described = app(EntrySources::class)->describe([$reversal])[$reversal->id];
        $this->assertSame(['Void of', 'Deposit 1'], [$described['before'], $described['name']]);
        $this->assertSame($deposit->id, (int) HistoryEntry::query()->where('action', Action::DEPOSIT_VOIDED)->sole()->subject_id);

        // Once only: the same form, or the same void with a fresh key, gives the first; a different one is refused.
        $before = $this->digestOfTheBank();
        $this->assertSame([$void->id, $void->id], [$this->voidDeposit($deposit, '2027-05-09', 'Other', 'void')->id, $this->voidDeposit($deposit, '2027-05-10', 'Counted wrong', 'fresh')->id]);
        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertChangesNothing(['already_void'], fn () => $this->voidDeposit($deposit, '2027-05-10', 'Other', 'other'), 'It was voided already, on May 10, 2027');
        $this->assertSame(['already_void'], array_column(app(Deposits::class)->voidRefusalsOn($deposit, '2027-05-10'), 'reason'));
        $this->assertTheBooksHold();
    }

    public function test_what_a_deposits_void_is_refused_for(): void
    {
        $deposit = $this->deposit($this->depositForm([$this->payment()]));
        $service = app(Deposits::class);

        foreach ([
            [['reason_required'], '2027-05-10', '  '], [['too_long'], '2027-05-10', str_repeat('r', 501)],
            [['void_before_document_date'], '2027-05-04', 'Wrong'], [['date_in_closed_books', 'void_before_document_date'], '2026-12-31', 'Wrong'],
        ] as [$reasons, $date, $reason]) {
            $this->assertChangesNothing($reasons, fn () => $this->voidDeposit($deposit, $date, $reason));
            $this->assertSame($reasons, array_column($service->voidRefusalsOn($deposit, $date, $reason), 'reason'));
        }

        $this->assertChangesNothing(['date_invalid'], fn () => $this->voidDeposit($deposit, 'soon'));
        $this->assertSame([], $service->voidRefusalsOn($deposit, '2027-05-10'));

        // The ledger takes no other reversal of its entry.
        $this->assertChangesNothing(['entry_from_document'], fn () => app(Reversal::class)->reverse($deposit->entry_id, '2027-05-10', 'By hand'));

        // A key another document's void used is a fault, not an answer.
        $this->voidPayment($this->payment(), key: 'one key');
        $this->expectException(InvalidArgumentException::class);
        $this->voidDeposit($deposit, key: 'one key');
    }

    public function test_a_deposit_in_closed_books_is_voided_in_open_ones(): void
    {
        $deposit = $this->deposit($this->depositForm([$this->payment(date: '2027-04-02')], [], ['deposit_date' => '2027-04-03']));
        app(Lock::class)->close('2027-04-30');
        $this->assertChangesNothing(['date_in_closed_books'], fn () => $this->voidDeposit($deposit, '2027-04-30'));
        $this->voidDeposit($deposit, '2027-05-01');
        $this->assertSame([0, 10000], [$this->undeposited('2027-04-30'), $this->undeposited('2027-05-01')]);
        $this->assertTheBooksHold();
    }

    public function test_a_payment_in_a_standing_deposit_is_voided_only_after_its_deposit(): void
    {
        $payment = $this->payment();
        $deposit = $this->deposit($this->depositForm([$payment]));
        $asked = fn (string $date): array => array_column(app(DocumentVoids::class)->refusals(DocumentVoids::CUSTOMER_PAYMENT, $payment->id, $date), 'reason');

        $this->assertChangesNothing(['payment_in_deposit'], fn () => $this->voidPayment($payment), "Payment {$payment->id} is in deposit {$deposit->id}, which stands. Void the deposit first");
        $this->assertSame(['payment_in_deposit'], $asked('2027-05-10'));

        $this->voidDeposit($deposit, '2027-05-08');
        $this->assertChangesNothing(['void_before_deposit_void'], fn () => $this->voidPayment($payment, '2027-05-07'), 'was voided on May 8, 2027');
        $this->assertSame([['void_before_deposit_void'], []], [$asked('2027-05-07'), $asked('2027-05-08')]);
        $this->voidPayment($payment, '2027-05-08');
        $this->assertSame([0, 0, 0], array_map($this->undeposited(...), ['2027-05-07', '2027-05-08', '2027-05-10']));

        // Another payment, in no deposit, is nobody's business here.
        $this->voidPayment($this->payment());
        $this->assertTheBooksHold();
    }

    /** R15, with the return's rows written by the test: writing them is order step 10's. */
    public function test_a_return_holds_its_deposit_and_is_never_voided(): void
    {
        [$payment, $other] = [$this->payment(), $this->payment(2500)];
        $deposit = $this->deposit($this->depositForm([$payment, $other]));
        $apart = $this->deposit($this->depositForm([$this->payment(300)]));
        $this->voidPastItsDeposit($payment, '2027-05-09', 'The bank returned this payment.', md5('returned'));
        $return = $this->returnRow($payment, '2027-05-09');

        $this->assertChangesNothing(['deposit_has_return'], fn () => $this->voidDeposit($deposit), "The bank returned payment {$payment->id} of Deposit 1 on May 9, 2027 (Return 3)");
        $this->assertSame(['deposit_has_return'], array_column(app(Deposits::class)->voidRefusalsOn($deposit, '2027-05-10'), 'reason'));
        $this->assertChangesNothing(['return_not_voided'], fn () => $this->voidDeposit($return), 'Return 3 records that the bank took a payment back');
        $this->assertSame(['return_not_voided'], array_column(app(Deposits::class)->voidRefusalsOn($return, '2027-05-10'), 'reason'));
        $this->assertChangesNothing(['entry_from_document'], fn () => app(Reversal::class)->reverse($return->entry_id, '2027-05-10', 'By hand'));
        $this->assertSame('Return 3', app(EntrySources::class)->describe([LedgerEntry::query()->findOrFail($return->entry_id)])[$return->entry_id]['name']);

        // The deposit stands and still lists the payment; undeposited funds is empty.
        $read = app(DepositReading::class)->read($deposit);
        $this->assertSame([[$payment->id, $other->id], [$payment->id => $return->id]], [array_map(static fn (array $row): ?int => $row['line']->customer_payment_id, $read['payments']), array_map(static fn (Deposit $row): int => $row->id, $read['returned'])]);
        $this->assertSame([0, []], [$this->undeposited(), app(UndepositedFunds::class)->waiting()]);
        $this->assertChangesNothing(['deposit_payment_void', 'payment_in_deposit'], fn () => $this->deposit($this->depositForm([$payment], [], ['deposit_date' => '2027-05-10'])));

        // Its other payment is held as before, and another deposit is voided as before.
        $this->assertChangesNothing(['payment_in_deposit'], fn () => $this->voidPayment($other));
        $this->voidDeposit($apart);
        $this->assertStringContainsString('PASS: 2 deposits and 1 returned payment checked', $this->assertTheBooksHold());

        $this->expectException(LogicException::class);
        app(Deposits::class)->byRequestKey($return->request_key);
    }
}
