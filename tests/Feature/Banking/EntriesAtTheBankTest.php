<?php

namespace Tests\Feature\Banking;

use App\Banking\BankStarts;
use App\Banking\Deposits;
use App\Banking\RecordAs;
use App\Expenses\Expenses;
use App\Expenses\SalesTaxPayments;
use App\Expenses\Transfers;
use App\Expenses\VendorRefunds;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\DocumentVoids;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Refusal;
use App\Ledger\Reversal;
use App\Ledger\VoidChecks;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use App\Models\Transfer;
use App\Opening\OpeningBalances;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsFromBankLines;
use Tests\TestCase;

/**
 * What the bank has is not voided (App\Banking\EntriesAtTheBank and, for every
 * posting, ReversalsAtTheBank): each kind of document and a plain journal
 * entry, when it is matched, when it is on a finished statement, and when it
 * was settled at the bank start; and it is again once that is no longer so.
 */
class EntriesAtTheBankTest extends TestCase
{
    use RecordsFromBankLines;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
    }

    /** Record one the ordinary way, as a person does before the bank shows it. */
    private function recorded(RecordAs $kind, int $amount, string $date): Expense|Transfer|CustomerPayment|CustomerRefund|Deposit
    {
        // Its bank account and the rest are what a form from a bank line would say; the key is a person's own.
        $fields = $this->fieldsOf($kind, $amount) + ['amount_minor' => abs($amount), $kind->dateField() => $date];
        $fields += $kind === RecordAs::Transfer ? [$amount < 0 ? 'from_account_id' : 'to_account_id' => $this->accountId('1010')] : ['account_id' => $this->accountId('1010')];
        $key = md5('by hand '.random_int(0, PHP_INT_MAX));

        return match ($kind) {
            RecordAs::Expense => app(Expenses::class)->record($fields, $key),
            RecordAs::VendorRefund => app(VendorRefunds::class)->record($fields, $key),
            RecordAs::Transfer => app(Transfers::class)->record($fields, $key),
            RecordAs::SalesTaxPayment => app(SalesTaxPayments::class)->record($fields, $key),
            RecordAs::CustomerPayment => app(CustomerPayments::class)->record($fields, $key),
            RecordAs::CustomerRefund => app(CustomerRefunds::class)->pay($fields['contact_id'], $fields, $key),
            RecordAs::Deposit => app(Deposits::class)->record($fields, $key),
        };
    }

    /** What a page would be told of a void today, before anyone asks for one. @return list<string> */
    private function toldBefore(Expense|Transfer|CustomerPayment|CustomerRefund|Deposit $document): array
    {
        $type = match (true) {
            $document instanceof CustomerPayment => DocumentVoids::CUSTOMER_PAYMENT,
            $document instanceof CustomerRefund => DocumentVoids::CUSTOMER_REFUND,
            default => $document::DOCUMENT_TYPE,
        };

        return array_map(static fn (Refusal $refusal): string => $refusal->reason, app(VoidChecks::class)->run($type, $document->id, '2027-05-10', false));
    }

    #[DataProvider('kinds')]
    public function test_a_document_matched_or_on_a_finished_statement_is_not_voided(RecordAs $kind, int $amount): void
    {
        $this->giveStart($this->startForm());
        $document = $this->recorded($kind, $amount, '2027-05-05');
        [$line] = $this->bankLines([['2027-05-06', $amount]]);
        $this->assertSame([], $this->toldBefore($document));
        $match = $this->makeMatch($this->matchForm([$line], [$this->lineOn($document->entry_id)]));

        $this->assertChangesNothing(['entry_matched'], fn () => $this->voidAny($document), "This is matched to the bank's line of May 6, 2027. Take the match off first.");
        $this->assertSame(['entry_matched'], $this->toldBefore($document));
        // Its entry cannot be reversed past its document either, and the posting asks the same.
        $this->assertChangesNothing(['entry_from_document', 'entry_matched'], fn () => app(Reversal::class)->reverse($document->entry_id, '2027-05-10', 'By hand'));

        $statement = $this->statementRow('1010', '2027-05-07');
        $says = 'This is on the statement reconciled through May 7, 2027. It cannot be voided. If that statement is the latest, it can be undone first. If only the account was wrong, a journal entry moves the amount between the two accounts, and the bank is not touched.';
        $this->assertChangesNothing(['entry_reconciled'], fn () => $this->voidAny($document), $says.($kind === RecordAs::CustomerPayment ? ' If the bank returned the payment, record that from the bank\'s own line.' : ''));
        $this->assertSame(['entry_reconciled'], $this->toldBefore($document));

        // Undone, it is only matched; and with the match off, it is voided.
        DB::table('reconciliation_undos')->insert(['reconciliation_id' => $statement, 'reason' => 'A wrong match', 'undone_at' => '2027-05-10 12:00:00', 'undone_by' => 1]);
        $this->assertChangesNothing(['entry_matched'], fn () => $this->voidAny($document));
        $this->takeOff($match);
        $this->assertSame([], $this->toldBefore($document));
        $this->assertTrue($this->voidAny($document)->wasRecentlyCreated);
        $this->assertTheBooksHold();
    }

    #[DataProvider('kinds')]
    public function test_a_document_settled_at_the_start_is_not_voided_while_the_start_stands(RecordAs $kind, int $amount): void
    {
        $document = $this->recorded($kind, $amount, '2027-05-04');
        $start = $this->giveStart($this->startForm(['start_date' => '2027-05-08']));
        $this->assertChangesNothing(['entry_settled'], fn () => $this->voidAny($document), 'This was already at the bank when the bank start of May 8, 2027 was given. It cannot be voided while that start stands.');
        $this->assertSame(['entry_settled'], $this->toldBefore($document));

        app(BankStarts::class)->takeOff($start, 'A wrong month');
        $this->assertTrue($this->voidAny($document)->wasRecentlyCreated);
        $this->assertTheBooksHold();
    }

    /** R23: a journal entry has no document's service to refuse for it, so the posting does. */
    public function test_a_journal_entry_is_held_the_same(): void
    {
        [$settled, $outstanding] = [$this->moneyLine('2027-04-20', -700), $this->moneyLine('2027-04-28', -900)];
        $start = $this->giveStart($this->startForm(['outstanding' => [$outstanding->id]]));
        $later = $this->moneyLine('2027-05-05', -300);
        $reverse = static fn (LedgerLine $line) => static fn () => app(Reversal::class)->reverse($line->entry_id, '2027-05-10', 'Wrong');
        [$one, $two] = $this->bankLines([['2027-05-05', -300], ['2027-05-06', -900]]);

        $this->assertChangesNothing(['entry_settled'], $reverse($settled), 'It cannot be reversed while that start stands.');
        $match = $this->makeMatch($this->matchForm([$one], [$later]));
        $byItem = $this->makeMatch($this->matchForm([$two], [$start->items->sole()]));
        $this->assertChangesNothing(['entry_matched'], $reverse($later), 'of May 5, 2027');
        $this->assertChangesNothing(['entry_matched'], $reverse($outstanding), 'of May 6, 2027');

        $this->statementRow('1010', '2027-05-05');
        $this->assertChangesNothing(['entry_reconciled'], $reverse($later), 'It cannot be reversed. If that statement is the latest');
        $this->assertChangesNothing(['match_reconciled'], fn () => $this->takeOff($match, null));
        $this->assertChangesNothing(['entry_matched'], $reverse($outstanding), 'of May 6, 2027');
        $this->takeOff($byItem, null);
        $this->assertTrue($reverse($outstanding)()->wasRecentlyCreated);
        $this->assertTheBooksHold();
    }

    public function test_the_refusal_names_what_the_match_holds_it_to(): void
    {
        $this->giveStart($this->startForm());
        [$a, $b, $c, $d, $e] = $this->bankLines([['2027-05-03', -100], ['2027-05-04', -200], ['2027-05-05', -300], ['2027-05-06', -400], ['2027-05-07', -500]]);
        $reverse = static fn (LedgerLine $line) => static fn () => app(Reversal::class)->reverse($line->entry_id, '2027-05-10', 'Wrong');

        $this->makeMatch($this->matchForm([$b, $a], [$two = $this->moneyLine('2027-05-03', -300)]));
        $this->assertChangesNothing(['entry_matched'], $reverse($two), "matched to the bank's lines of May 3, 2027 and May 4, 2027.");
        $this->makeMatch($this->matchForm([$e, $c, $d], [$three = $this->moneyLine('2027-05-03', -1200)]));
        $this->assertChangesNothing(['entry_matched'], $reverse($three), "matched to 3 of the bank's lines, from May 5, 2027 to May 7, 2027.");

        // The books' error and its correction, matched to each other with a reason.
        [$error, $correction] = [$this->moneyLine('2027-05-04', -800), $this->moneyLine('2027-05-05', 800)];
        $match = $this->makeMatch(['reason' => 'Entered twice'] + $this->matchForm([], [$error, $correction]));
        $this->assertChangesNothing(['entry_matched'], $reverse($error), 'matched to other lines in the books.');
        $this->statementRow('1010', '2027-05-06', lastMatch: $match->id);
        $this->assertChangesNothing(['entry_reconciled'], $reverse($correction), 'reconciled through May 6, 2027');
    }

    /** R20: a payment that waits has no line at the bank; its deposit has, and holds it. */
    public function test_a_payment_in_undeposited_funds_is_held_by_its_deposit(): void
    {
        $this->giveStart($this->startForm());
        [$payment, $waiting] = [$this->payment(), $this->payment(300)];
        $deposit = $this->deposit($this->depositForm([$payment]));
        [$line] = $this->bankLines([['2027-05-06', 10000]]);
        $match = $this->makeMatch($this->matchForm([$line], [$this->lineOn($deposit->entry_id)]));
        $this->assertChangesNothing(['payment_in_deposit'], fn () => $this->voidAny($payment));
        $this->assertTrue($this->voidAny($waiting)->wasRecentlyCreated);
        $this->assertChangesNothing(['entry_matched'], fn () => $this->voidAny($deposit));
        $this->takeOff($match, null);
        $this->voidAny($deposit);
        $this->assertTrue($this->voidAny($payment)->wasRecentlyCreated);
        $this->assertTheBooksHold();
    }

    /** Correcting the opening balances reverses their entry, whose bank balance a start then counted on. */
    public function test_the_opening_entry_is_not_corrected_under_a_bank_start(): void
    {
        $opening = LedgerEntry::query()->where('kind', 'opening')->sole();
        $lines = $opening->lines()->orderBy('line_no')->get()->map(static fn (LedgerLine $line): LineInput => new LineInput($line->account_id, $line->amount_minor, $line->contact_id))->all();
        app(Lock::class)->reopen(null, 'The opening balances were wrong');
        $start = $this->giveStart($this->startForm());
        $correct = static fn () => app(OpeningBalances::class)->correct(substr((string) $opening->entry_date, 0, 10), array_reverse($lines));
        $this->assertChangesNothing(['entry_settled'], $correct);
        app(BankStarts::class)->takeOff($start, 'The opening balances were wrong');
        $this->assertTrue($correct()->wasRecentlyCreated);
    }
}
