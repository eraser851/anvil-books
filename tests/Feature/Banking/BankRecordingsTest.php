<?php

namespace Tests\Feature\Banking;

use App\Banking\BankImports;
use App\Banking\BankMatches;
use App\Banking\BankMatchReading;
use App\Banking\BankRecordings;
use App\Banking\BankStarts;
use App\Banking\BankSuggestions;
use App\Banking\RecordAs;
use App\Ledger\Dates;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\Transfer;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsFromBankLines;
use Tests\TestCase;

/**
 * Recording from a bank line (App\Banking\BankRecordings): each kind, by its
 * own service and with its match, or not at all.
 */
class BankRecordingsTest extends TestCase
{
    use RecordsFromBankLines;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    #[DataProvider('kinds')]
    public function test_each_kind_is_recorded_with_its_match(RecordAs $kind, int $amount): void
    {
        [$line] = $this->bankLines([['2027-05-06', $amount]]);
        $fields = $this->fieldsOf($kind, $amount);
        $entries = DB::table('ledger_entries')->count();
        $match = $this->recordFrom($line, $kind, $fields);
        $document = $this->documentOf($match);
        $key = substr(hash('sha256', "bank-line|{$line->id}|{$kind->value}|0"), 0, 32);

        $this->assertSame(['recorded', $line->account_id, null, null, $key, $key], [$match->made, $match->account_id, $match->rule_id, $match->reason, $match->request_key, $document->request_key]);
        $this->assertSame($entries + 1, DB::table('ledger_entries')->count(), 'one entry');
        $money = $this->lineOn($document->entry_id);
        $this->assertSame([$amount, '2027-05-06'], [$money->amount_minor, Dates::plain($money->entry_date)]);
        $this->assertSame([[$line->id, null, null, $amount], [null, $money->id, null, $amount]], $match->lines()->orderBy('id')->get()->map(static fn ($row): array => [$row->bank_line_id, $row->ledger_line_id, $row->start_item_id, $row->amount_minor])->all());
        $this->assertSame([], app(BankSuggestions::class)->read($line->account_id)->lines, 'nothing is left to match');
        $this->assertTheBooksHold();

        // The same form again is the same match, and writes nothing.
        $before = $this->digestOfTheBank();
        $again = $this->recordFrom($line, $kind, $fields);
        $this->assertSame([$match->id, false, $before], [$again->id, $again->wasRecentlyCreated, $this->digestOfTheBank()]);

        // What it made is not voided while they are matched, and is once they are not; the line is then recorded anew.
        $this->assertChangesNothing(['entry_matched'], fn () => $this->voidAny($document), "matched to the bank's line of May 6, 2027. Take the match off first.");
        $this->assertChangesNothing(['reason_required'], fn () => app(BankMatches::class)->takeOff($match));
        $this->takeOff($match);
        $this->voidAny($document, '2027-05-06');
        $before = $this->digestOfTheBank();
        $this->assertSame([$match->id, $before], [$this->recordFrom($line, $kind, $fields)->id, $this->digestOfTheBank()], 'a form of the first attempt still answers with what it made (R11)');
        $this->assertSame([$line->id => 1], app(BankMatchReading::class)->attempts([$line->id]));
        $anew = $this->recordFrom($line, $kind, $fields, 1);
        $this->assertNotSame([$match->id, $document->id], [$anew->id, $this->documentOf($anew)->id]);
        $this->assertTheBooksHold();
    }

    /** Framework ask 4: a caller's transaction that ends badly takes all of it back, whichever service wrote. */
    #[DataProvider('kinds')]
    public function test_each_kind_joins_the_callers_transaction(RecordAs $kind, int $amount): void
    {
        [$line] = $this->bankLines([['2027-05-06', $amount]]);
        $fields = $this->fieldsOf($kind, $amount);
        $before = $this->digestOfTheBank();

        try {
            DB::transaction(function () use ($line, $kind, $fields): void {
                $match = $this->recordFrom($line, $kind, $fields);
                $this->assertTrue($match->wasRecentlyCreated && $this->documentOf($match)->exists);

                throw new RuntimeException('The caller changed its mind.');
            });
            $this->fail('The caller\'s own error comes out.');
        } catch (RuntimeException $error) {
            $this->assertSame('The caller changed its mind.', $error->getMessage());
        }

        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertTrue($this->recordFrom($line, $kind, $fields)->wasRecentlyCreated);
    }

    #[DataProvider('kinds')]
    public function test_what_is_not_the_banks_is_refused_and_leaves_nothing(RecordAs $kind, int $amount): void
    {
        [$line, $other, $late] = $this->bankLines([['2027-05-06', $amount], ['2027-05-06', -$amount], ['2027-05-04', $amount]]);
        $fields = $this->fieldsOf($kind, $amount);
        $record = fn (array $more, ?BankLine $from = null, int $attempt = 0) => fn () => $this->recordFrom($from ?? $line, $kind, $more + $fields, $attempt);
        $account = $kind !== RecordAs::Transfer ? 'account_id' : ($amount < 0 ? 'from_account_id' : 'to_account_id');

        $this->assertChangesNothing(['recorded_amount_differs'], $record(['amount_minor' => abs($amount) + 1]), 'the form says another amount');
        $this->assertChangesNothing(['recorded_amount_differs'], $record(['amount_minor' => 'a lot']));
        $this->assertChangesNothing(['recorded_account_differs'], $record([$account => $this->accountId('2010')]), "The bank's line is on 1010 ");
        $this->assertChangesNothing(['recorded_amount_differs', 'recorded_account_differs'], $record(['amount_minor' => 1, $account => $this->accountId('2010')]));
        $this->assertChangesNothing(['recorded_after_the_bank'], $record([$kind->dateField() => '2027-05-07']), "The bank's line is of May 6, 2027. Give that date or an earlier one.");
        $this->assertChangesNothing(['line_changed'], $record([], attempt: 1));

        // The service's own reasons come out as they are, and it leaves nothing either.
        $this->assertChangesNothing(['too_long'], $record(['memo' => str_repeat('x', 501)]));

        if ($kind !== RecordAs::Transfer) {
            $this->assertChangesNothing(['recorded_wrong_way'], $record([], $other), $amount < 0 ? 'which is money in.' : 'which is money out.');
        }

        // Given as the bank has them, or earlier, they are taken.
        $match = $record(['amount_minor' => (string) abs($amount), $account => $line->account_id, $kind->dateField() => '2027-05-05'])();
        $this->assertSame('2027-05-05', Dates::plain($this->lineOn($this->documentOf($match)->entry_id)->entry_date));

        // A line in a match, or taken off with its import, is not recorded.
        $this->assertChangesNothing(['bank_line_matched'], fn () => $this->recordFrom($line, $kind !== RecordAs::Transfer ? RecordAs::Transfer : ($amount < 0 ? RecordAs::Expense : RecordAs::VendorRefund)));
        app(BankMatches::class)->takeOff($match, 'A wrong line');
        app(BankImports::class)->takeOff($line->bank_import_id, 'Another account\'s');
        $this->assertChangesNothing(['bank_line_not_counted'], fn () => $this->recordFrom($late, RecordAs::Transfer));
    }

    public function test_a_deposit_and_a_tax_payment_come_to_the_banks_amount_by_themselves(): void
    {
        [$in, $out] = $this->bankLines([['2027-05-06', 9700], ['2027-05-06', -500]]);
        $payment = $this->payment();
        $deposit = ['payments' => [$payment->id], 'lines' => []];
        $this->assertChangesNothing(['recorded_amount_differs'], fn () => $this->recordFrom($in, RecordAs::Deposit, $deposit), "The bank's line is for \$97.00, and a deposit comes to \$100.00.");
        $fee = [['account_id' => $this->accountId('6030'), 'amount_minor' => -300, 'memo' => 'Fee']];
        $this->assertSame(9700, $this->documentOf($this->recordFrom($in, RecordAs::Deposit, ['lines' => $fee] + $deposit))->amount_minor);

        $tax = $this->fieldsOf(RecordAs::SalesTaxPayment, -504);
        $this->assertChangesNothing(['recorded_amount_differs'], fn () => $this->recordFrom($out, RecordAs::SalesTaxPayment, $tax), 'a sales tax payment comes to $5.04.');
        $this->recordFrom($out, RecordAs::SalesTaxPayment, ['lines' => [['account_id' => $this->accountId('8010'), 'amount_minor' => -4]]] + $tax);
        $this->assertTheBooksHold();
    }

    public function test_only_this_accounts_side_of_a_transfer_is_matched(): void
    {
        $this->giveStart($this->startForm(code: '1020'), 'savings');
        [$out] = $this->bankLines([['2027-05-06', -4200]]);
        [$in] = $this->bankLines([['2027-05-07', 4200]], '1020');
        $transfer = $this->documentOf($this->recordFrom($out, RecordAs::Transfer));
        $this->assertInstanceOf(Transfer::class, $transfer);

        // The other side waits for the other account's own line, which is matched and not recorded again.
        $other = $this->lineOn($transfer->entry_id, '1020');
        $this->assertSame([$in->id => [[[$in->id], [$other->id], [], 'amount', true]]], $this->suggested('1020'));
        $this->makeMatch($this->matchForm([$in], [$other], '1020'));
        $this->assertChangesNothing(['entry_matched', 'entry_matched'], fn () => $this->voidAny($transfer));
        $this->assertTheBooksHold();
    }

    public function test_a_line_in_closed_books_is_recorded_on_the_first_open_date(): void
    {
        app(BankStarts::class)->takeOff((int) DB::table('bank_starts')->max('id'), 'An earlier one');
        $this->giveStart($this->startForm(['start_date' => '2026-11-30']), 'earlier');
        [$line, $open] = $this->bankLines([['2026-12-20', -4200], ['2027-05-06', -4200]]);
        $service = app(BankRecordings::class);
        $this->assertSame(['2027-01-01', '2027-05-06'], [$service->startingDate($line), $service->startingDate($open)]);

        $on = fn (?string $date) => fn () => $this->recordFrom($line, RecordAs::Expense, ['expense_date' => $date] + $this->fieldsOf(RecordAs::Expense, -4200));
        $this->assertChangesNothing(['date_in_closed_books'], $on(null));
        $this->assertChangesNothing(['date_in_closed_books'], $on('2026-12-20'));
        $this->assertChangesNothing(['recorded_after_the_bank'], $on('2027-01-02'), 'is of December 20, 2026, which is in closed books. Give the first open date, January 1, 2027.');
        $this->assertSame('2027-01-01', Dates::plain((string) $this->documentOf($on('2027-01-01')())->expense_date));
        $this->assertTheBooksHold();
    }

    public function test_an_account_with_no_bank_start_and_a_line_before_one_record_nothing(): void
    {
        [$line, $later] = $this->bankLines([['2027-05-02', -4200], ['2027-05-06', -4200]]);
        app(BankStarts::class)->takeOff((int) DB::table('bank_starts')->max('id'), 'A later one');
        $this->assertChangesNothing(['no_bank_start'], fn () => $this->recordFrom($line, RecordAs::Expense));
        $this->giveStart($this->startForm(['start_date' => '2027-05-03']), 'later');
        $this->assertChangesNothing(['bank_line_not_counted'], fn () => $this->recordFrom($line, RecordAs::Expense));
        $this->assertTrue($this->recordFrom($later, RecordAs::Expense)->wasRecentlyCreated);
    }

    public function test_the_form_starts_with_what_the_bank_says(): void
    {
        [$check, $fee, $in] = $this->bankLines([['2027-05-06', -4200, 'CHECK 1301', '1301'], ['2027-05-06', -700, 'FEE'], ['2027-05-06', 900, 'DEPOSIT']]);
        $this->giveStart($this->startForm(code: '2010'), 'card');
        [$charge] = $this->bankLines([['2027-05-06', -1500, 'PARTS']], '2010');
        $service = app(BankRecordings::class);
        $common = ['amount_minor' => 4200, 'account_id' => $check->account_id, 'expense_date' => '2027-05-06', 'memo' => 'CHECK 1301'];
        $this->assertSame($common + ['method' => 'check', 'reference' => '1301'], $service->startingForm($check, RecordAs::Expense));
        $this->assertSame(['other', null], array_values(array_intersect_key($service->startingForm($fee, RecordAs::Expense), ['method' => 0, 'reference' => 0])));
        $this->assertSame('card', $service->startingForm($charge, RecordAs::Expense)['method']);
        $this->assertSame(['amount_minor' => 4200, 'from_account_id' => $check->account_id, 'transfer_date' => '2027-05-06', 'memo' => 'CHECK 1301', 'reference' => '1301'], $service->startingForm($check, RecordAs::Transfer));
        $this->assertSame(['amount_minor' => 900, 'account_id' => $in->account_id, 'deposit_date' => '2027-05-06', 'memo' => 'DEPOSIT'], $service->startingForm($in, RecordAs::Deposit));

        // A file's words may be longer than a memo holds: the memo starts with as many as fit, and the form is recorded.
        [$wordy] = $this->bankLines([['2027-05-07', -300, str_repeat('LONG WORDS ', 60)]]);
        $form = $service->startingForm($wordy, RecordAs::Expense);
        $this->assertGreaterThan(500, mb_strlen((string) $wordy->description));
        $this->assertSame(500, mb_strlen($form['memo']));
        $this->assertTrue($this->recordFrom($wordy, RecordAs::Expense, ['memo' => $form['memo']] + $this->fieldsOf(RecordAs::Expense, -300))->wasRecentlyCreated);

        $this->expectExceptionMessage("A deposit can't be recorded from the bank's line of May 6, 2027");
        $service->startingForm($check, RecordAs::Deposit);
    }

    /** One way in: a match that names a document is written by the two that made it, and only the bank's own check of the return is let past. */
    public function test_nothing_else_writes_such_a_match_or_uses_the_returns_pass(): void
    {
        $callers = [];

        foreach (['->ofWhatWasMade(', 'ReturnedPayments::is', 'self::$returning['] as $call) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (str_contains((string) file_get_contents((string) $file), $call)) {
                    $callers[$call][] = $file->getBasename();
                }
            }

            sort($callers[$call]);
        }

        $this->assertSame(['->ofWhatWasMade(' => ['BankRecordings.php', 'ReturnedPayments.php'], 'ReturnedPayments::is' => ['EntriesAtTheBank.php', 'PaymentsInDeposits.php'], 'self::$returning[' => ['ReturnedPayments.php']], $callers);
        $this->assertSame(0, BankMatch::query()->count());
    }
}
