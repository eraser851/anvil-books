<?php

namespace Tests\Feature\Banking;

use App\Banking\BankCheck;
use App\Banking\BankMatches;
use App\Banking\BankMatchReading;
use App\Banking\BankRecordings;
use App\Banking\BankStarts;
use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Bills\BillPayments;
use App\Bills\VendorCreditRefunds;
use App\Http\Banking\RecordWords;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBillsFromBankLines;
use Tests\TestCase;

/**
 * Bills at the bank (the bills plan's section F): a payment of bills and a
 * vendor's refund of a credit recorded from a bank line, as BankRecordingsTest
 * has the seven older kinds; both held by a match, a statement and a start; and
 * a payment of bills the bank returned, as ReturnedPaymentsTest has a
 * customer's. Neither kind has a page yet.
 */
class BillsAtTheBankTest extends TestCase
{
    use RecordsBillsFromBankLines;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillsAtTheBank();
    }

    #[DataProvider('kindsOfBills')]
    public function test_each_is_recorded_with_its_match(RecordAs $kind, int $amount): void
    {
        [$line] = $this->bankLines([['2027-05-06', $amount]]);
        $fields = $this->fieldsOfBills($kind, $amount);
        $entries = DB::table('ledger_entries')->count();
        $match = $this->recordFrom($line, $kind, $fields);
        $document = $this->madeOf($match);
        $key = substr(hash('sha256', "bank-line|{$line->id}|{$kind->value}|0"), 0, 32);
        $this->assertSame(['recorded', $kind->value, $key, $key], [$match->made, $match->document_type, $match->request_key, $document->request_key]);
        $this->assertSame($entries + 1, DB::table('ledger_entries')->count(), 'one entry');
        $money = $this->lineOn($document->entry_id);
        $this->assertSame([$amount, '2027-05-06'], [$money->amount_minor, Dates::plain($money->entry_date)]);
        $this->assertSame([[$line->id, null], [null, $money->id]], $match->lines()->orderBy('id')->get()->map(static fn ($row): array => [$row->bank_line_id, $row->ledger_line_id])->all());
        $this->assertTheBooksCheck();

        $before = $this->digestOfTheBank();
        $again = $this->recordFrom($line, $kind, $fields);
        $this->assertSame([$match->id, false, $before], [$again->id, $again->wasRecentlyCreated, $this->digestOfTheBank()], 'the same form twice');

        // Held while matched; voided once the match is off; and then recorded anew from the same line.
        $this->assertChangesNothing(['entry_matched'], fn () => $this->voidIt($document), "matched to the bank's line of May 6, 2027. Take the match off first.");
        $this->assertChangesNothing(['reason_required'], fn () => app(BankMatches::class)->takeOff($match));
        $this->takeOff($match);
        $this->voidIt($document, '2027-05-06');
        $before = $this->digestOfTheBank();
        $this->assertSame([$match->id, $before], [$this->recordFrom($line, $kind, $fields)->id, $this->digestOfTheBank()], 'a form of the first attempt still answers with what it made');
        $this->assertSame([$line->id => 1], app(BankMatchReading::class)->attempts([$line->id]));
        $this->assertNotSame($document->id, $this->madeOf($this->recordFrom($line, $kind, $fields, 1))->id);
        $this->assertTheBooksCheck();
    }

    #[DataProvider('kindsOfBills')]
    public function test_each_joins_the_callers_transaction(RecordAs $kind, int $amount): void
    {
        [$line] = $this->bankLines([['2027-05-06', $amount]]);
        $fields = $this->fieldsOfBills($kind, $amount);
        $before = $this->digestOfTheBank();

        try {
            DB::transaction(function () use ($line, $kind, $fields): void {
                $this->assertTrue($this->madeOf($this->recordFrom($line, $kind, $fields))->exists);

                throw new RuntimeException('The caller changed its mind.');
            });
            $this->fail('The caller\'s own error comes out.');
        } catch (RuntimeException $error) {
            $this->assertSame('The caller changed its mind.', $error->getMessage());
        }

        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertTrue($this->recordFrom($line, $kind, $fields)->wasRecentlyCreated);
    }

    #[DataProvider('kindsOfBills')]
    public function test_what_is_not_the_banks_is_refused_and_leaves_nothing(RecordAs $kind, int $amount): void
    {
        [$line, $other] = $this->bankLines([['2027-05-06', $amount], ['2027-05-06', -$amount]]);
        $fields = $this->fieldsOfBills($kind, $amount);
        $record = fn (array $more, ?BankLine $from = null, int $attempt = 0) => fn () => $this->recordFrom($from ?? $line, $kind, $more + $fields, $attempt);
        $name = $kind === RecordAs::BillPayment ? 'A bill payment' : 'A vendor\'s refund of a credit';

        $this->assertChangesNothing(['recorded_amount_differs'], $record(['amount_minor' => abs($amount) + 1]));
        $this->assertChangesNothing(['recorded_account_differs'], $record(['account_id' => $this->accountId('2010')]), "The bank's line is on 1010 ");
        $this->assertChangesNothing(['recorded_after_the_bank'], $record([$kind->dateField() => '2027-05-07']), 'Give that date or an earlier one.');
        $this->assertChangesNothing(['line_changed'], $record([], attempt: 1));
        $this->assertChangesNothing(['too_long'], $record(['memo' => str_repeat('x', 501)]));
        $this->assertChangesNothing(['recorded_wrong_way'], $record([], $other), $name);

        $match = $record([$kind->dateField() => '2027-05-05'])();
        $this->assertSame('2027-05-05', Dates::plain($this->lineOn($this->madeOf($match)->entry_id)->entry_date));
        $this->assertChangesNothing(['bank_line_matched'], fn () => $this->recordFrom($line, RecordAs::Transfer));
    }

    /** The payment's own rules, whole: bills in part, several, more than is owed, another vendor's, and the rest kept. */
    public function test_the_bills_a_payment_from_the_bank_pays_are_the_forms(): void
    {
        [$line, $second] = $this->bankLines([['2027-05-06', -9000], ['2027-05-07', -4000]]);
        [$one, $two] = [$this->billOf(6000), $this->billOf(8000)];
        $theirs = $this->recordBill($this->billForm(['contact_id' => $this->vendor('Cedar Lane Properties')->id, 'bill_date' => '2027-05-05', 'total_minor' => 9000]), 'theirs');
        $pays = fn (array $of, bool $keep = false): array => ['contact_id' => $this->vendor()->id, 'method' => 'other', 'applications' => array_map(static fn (array $row): array => ['vendor_bill_id' => $row[0]->id, 'amount_minor' => $row[1]], $of), 'keep_credit' => $keep];

        foreach ([$pays([[$one, 6001], [$two, 2999]]), $pays([[$theirs, 9000]]), $pays([[$one, 6000]]), $pays([])] as $form) {
            $reasons = array_map(static fn (Refusal $refusal): string => $refusal->reason, app(BankRecordings::class)->preview($line, RecordAs::BillPayment, $form, 0)['refusals'] ?? []);
            $this->assertNotSame([], $reasons);
            $this->assertChangesNothing($reasons, fn () => $this->recordFrom($line, RecordAs::BillPayment, $form));
        }

        $this->recordFrom($line, RecordAs::BillPayment, $pays([[$one, 6000], [$two, 3000]]));
        $this->assertSame([0, 5000], [$this->owed($one), $this->owed($two)]);
        $kept = $this->madeOf($this->recordFrom($second, RecordAs::BillPayment, $pays([[$two, 1000]], true)));
        $this->assertInstanceOf(BillPayment::class, $kept);
        $this->assertSame([4000, 3000], [$this->owed($two), $this->left($kept)]);
        $this->assertTheBooksCheck();
    }

    /** One after the other, what BillsAtTheBankTwoProcessTest has at once. */
    public function test_a_line_or_a_bill_is_not_used_twice(): void
    {
        [$line, $second] = $this->bankLines([['2027-05-06', -5000], ['2027-05-06', -5000]]);
        $fields = $this->fieldsOfBills(RecordAs::BillPayment, -5000);
        $this->recordFrom($line, RecordAs::BillPayment, $fields);
        $this->assertChangesNothing(['bank_line_matched'], fn () => $this->recordFrom($line, RecordAs::Expense));
        $this->assertChangesNothing(['application_over_open_balance'], fn () => $this->recordFrom($second, RecordAs::BillPayment, $fields));
    }

    #[DataProvider('kindsOfBills')]
    public function test_the_question_says_what_recording_then_does(RecordAs $kind, int $amount): void
    {
        [$line] = $this->bankLines([['2027-05-06', $amount, 'KEYLINE PARTS SUPPLY']]);
        $fields = $this->fieldsOfBills($kind, $amount);
        $before = $this->digestOfTheBank();
        $asked = app(BankRecordings::class)->preview($line, $kind, $fields, 0);
        $refused = app(BankRecordings::class)->preview($line, $kind, ['amount_minor' => 1] + $fields, 0);
        $this->assertSame($before, $this->digestOfTheBank(), 'a question writes nothing');
        $this->assertSame([['recorded_amount_differs'], [], []], [array_column(array_map(static fn (Refusal $of): array => ['reason' => $of->reason], $refused['refusals'] ?? []), 'reason'), $refused['lines'] ?? null, $refused['notices'] ?? null]);
        $this->assertSame([[], []], [$asked['refusals'] ?? null, $asked['notices'] ?? null], 'nothing is said of open bills when it is no expense');
        $document = $this->madeOf($this->recordFrom($line, $kind, $fields));
        $this->assertSame(
            DB::table('ledger_lines')->where('entry_id', $document->entry_id)->orderBy('line_no')->get()->map(static fn (object $row): array => [(int) $row->account_id, (int) $row->amount_minor, $row->contact_id === null ? null : (int) $row->contact_id])->all(),
            array_map(static fn (LineInput $of): array => [$of->account, $of->amountMinor, $of->contactId], $asked['lines'] ?? []),
        );
        $this->assertNull(app(BankRecordings::class)->preview($line, $kind, $fields, 0), 'recorded already');
    }

    /** The payment's own notice, of a check number used before, comes through the bank's question. */
    public function test_the_notices_of_the_payments_own_question_are_given(): void
    {
        $this->payBills($this->billPaymentForm(['reference' => '1207', 'payment_date' => '2027-05-05'], [[$this->billOf(), 5000]]), 'earlier');
        [$line] = $this->bankLines([['2027-05-06', -5000, 'CHECK 1207', '1207']]);
        $service = app(BankRecordings::class);
        $form = $service->startingForm($line, RecordAs::BillPayment);
        $this->assertSame(['amount_minor' => 5000, 'account_id' => $line->account_id, 'payment_date' => '2027-05-06', 'memo' => 'CHECK 1207', 'method' => 'check', 'reference' => '1207'], $form);
        $notices = $service->preview($line, RecordAs::BillPayment, $form + $this->fieldsOfBills(RecordAs::BillPayment, -5000), 0)['notices'] ?? [];
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('Check 1207 is used on 1010 Checking already: Bill payment 1', $notices[0]);
    }

    /** By hand or from the bank, what is posted is the same. */
    #[DataProvider('kindsOfBills')]
    public function test_recorded_from_the_bank_or_typed_by_hand_it_posts_the_same(RecordAs $kind, int $amount): void
    {
        [$line] = $this->bankLines([['2027-05-06', $amount]]);
        $fields = $this->fieldsOfBills($kind, $amount);
        $typed = $fields + ['amount_minor' => abs($amount), 'account_id' => $this->accountId('1010'), $kind->dateField() => '2027-05-06'];
        DB::beginTransaction();
        $document = $kind === RecordAs::BillPayment ? app(BillPayments::class)->record($typed, md5('by hand')) : app(VendorCreditRefunds::class)->record($typed, md5('by hand'));
        $byHand = $this->postedLines($document->entry_id);
        DB::rollBack();
        $this->assertSame($byHand, $this->postedLines($this->madeOf($this->recordFrom($line, $kind, $fields))->entry_id));
    }

    #[DataProvider('kindsOfBills')]
    public function test_one_matched_reconciled_or_settled_is_not_voided(RecordAs $kind, int $amount): void
    {
        [$line] = $this->bankLines([['2027-05-06', $amount]]);
        $match = $this->recordFrom($line, $kind, $this->fieldsOfBills($kind, $amount));
        $document = $this->madeOf($match);
        $this->assertChangesNothing(['entry_from_document', 'entry_matched'], fn () => app(Reversal::class)->reverse($document->entry_id, '2027-05-10', 'By hand'));
        $statement = $this->finishStatement('1010', '2027-05-07');
        $says = 'This is on the statement reconciled through May 7, 2027. It cannot be voided. If that statement is the latest, it can be undone first. If only the account was wrong, a journal entry moves the amount between the two accounts, and the bank is not touched.';

        try {
            $this->voidIt($document);
            $this->fail('It is on a finished statement.');
        } catch (Refused $refused) {
            $this->assertSame([$says.($kind === RecordAs::BillPayment ? ' If the bank returned the payment, record that from the bank\'s own line.' : '')], array_map(static fn (Refusal $of): string => $of->sentence, $refused->refusals()));
        }

        $this->undoStatement($statement);
        $this->takeOff($match);
        app(BankStarts::class)->takeOff((int) DB::table('bank_starts')->max('id'), 'Another month');
        $start = $this->giveStart($this->startForm(['start_date' => '2027-05-08']), 'later');
        $this->assertChangesNothing(['entry_settled'], fn () => $this->voidIt($document));
        app(BankStarts::class)->takeOff($start, 'A wrong month');
        $this->assertTrue($this->voidIt($document)->wasRecentlyCreated);
        $this->assertTheBooksCheck();
    }

    // ---- A returned payment of bills ---------------------------------------------------------------------------

    public function test_a_payment_of_bills_the_bank_returned(): void
    {
        [$out, $back] = $this->bankLines([['2027-05-05', -5000], ['2027-05-07', 5000, 'RETURNED CHECK']]);
        $fields = $this->fieldsOfBills(RecordAs::BillPayment, -5000);
        $bill = $fields['applications'][0]['vendor_bill_id'];
        $paid = $this->recordFrom($out, RecordAs::BillPayment, $fields);
        $payment = $this->madeOf($paid);
        $this->assertInstanceOf(BillPayment::class, $payment);
        // The month it went out in is finished; the return is a line of the next statement.
        $this->finishStatement('1010', '2027-05-06');
        $entries = DB::table('ledger_entries')->count();
        $before = $this->digestOfTheBank();
        $asked = app(ReturnedPayments::class)->preview($back, $payment, 0);
        $this->assertSame([[], [], $before], [$asked['refusals'] ?? null, $asked['return'] ?? null, $this->digestOfTheBank()]);

        $match = $this->bankReturns($back, $payment);
        $void = DocumentVoid::query()->sole();
        $key = substr(hash('sha256', "bank-line|{$back->id}|returned_bill_payment|0"), 0, 32);
        $this->assertSame(['returned', 'void', $void->id, null, $key], [$match->made, $match->document_type, $match->document_id, $match->reason, $match->request_key]);
        $this->assertSame(['bill_payment', $payment->id, '2027-05-07', 'The bank returned this payment.', $key], [$void->document_type, $void->document_id, Dates::plain((string) $void->void_date), $void->reason, $void->request_key]);
        $this->assertSame($entries + 1, DB::table('ledger_entries')->count());
        $this->assertSame([[$back->id, null], [null, $this->lineOn($void->reversal_entry_id)->id]], $match->lines()->orderBy('id')->get()->map(static fn ($line): array => [$line->bank_line_id, $line->ledger_line_id])->all());
        $this->assertSame(DB::table('ledger_lines')->where('entry_id', $void->reversal_entry_id)->orderBy('line_no')->pluck('amount_minor')->map(static fn ($cents): int => (int) $cents)->all(), array_map(static fn (LineInput $of): int => $of->amountMinor, $asked['void'] ?? []));

        // Its bill is owed again from that day; the payment's own match and the statement stay.
        $bill = VendorBill::query()->findOrFail($bill);
        $this->assertSame([0, 5000], [$this->owed($bill, '2027-05-06'), $this->owed($bill, '2027-05-07')]);
        $this->assertNull($paid->refresh()->removal);
        $this->assertChangesNothing(['match_reconciled'], fn () => $this->takeOff($paid));
        $this->assertTheBooksCheck();
        $this->assertSame([], app(BankCheck::class)->run());

        $before = $this->digestOfTheBank();
        $this->assertSame([$match->id, $before], [$this->bankReturns($back, $payment)->id, $this->digestOfTheBank()], 'the same form twice');
        $this->assertNull(app(ReturnedPayments::class)->preview($back, $payment, 0));

        // With a reason the return's match comes off; the void stands, and the line is matched to it by hand.
        $this->takeOff($match, 'Looking at the wrong line');
        $this->assertChangesNothing(['already_void'], fn () => $this->bankReturns($back, $payment, 1), "Bill payment {$payment->id} was voided already, on May 7, 2027. If this line of the bank's is its return, match the line to that.");
        $this->makeMatch($this->matchForm([$back], [$this->lineOn($void->reversal_entry_id)]));
        $this->assertTheBooksCheck();
    }

    public function test_every_refusal_of_a_return_changes_nothing(): void
    {
        [$payment, $savings] = [$this->paidBills(), $this->paidBills(code: '1020')];
        [$back, $out, $less, $early] = $this->bankLines([['2027-05-07', 5000], ['2027-05-07', -5000], ['2027-05-07', 4999], ['2027-05-04', 5000]]);
        $this->assertChangesNothing(['recorded_wrong_way'], fn () => $this->bankReturns($out, $payment), 'is money out. A payment of bills is returned by a line of money in.');
        $this->assertChangesNothing(['return_amount_differs'], fn () => $this->bankReturns($less, $payment), "The bank's line of May 7, 2027 is for \$49.99, and bill payment {$payment->id} is of \$50.00.");
        $this->assertChangesNothing(['return_of_another_account'], fn () => $this->bankReturns($back, $savings), "Bill payment {$savings->id} was paid from 1020 ");
        $this->assertChangesNothing(['void_before_document_date'], fn () => $this->bankReturns($early, $payment));
        $this->assertChangesNothing(['line_changed'], fn () => $this->bankReturns($back, $payment, 1));

        $match = $this->makeMatch($this->matchForm([$back], [$this->moneyLine('2027-05-07', 5000)]));
        $this->assertChangesNothing(['bank_line_matched'], fn () => $this->bankReturns($back, $payment));
        $this->takeOff($match, null);
        $this->voidIt($payment);
        $this->assertChangesNothing(['already_void'], fn () => $this->bankReturns($back, $payment, 1));
        $this->assertTheBooksCheck();
    }

    /** What the payment left and a vendor has since paid back stays: its void is refused, from the bank as by hand. */
    public function test_a_return_of_a_payment_whose_rest_was_paid_back_is_refused_as_its_void_is(): void
    {
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-05', 'method' => 'other', 'keep_credit' => true], [[$this->billOf(3000), 3000]]), 'over');
        $refund = $this->refundCredit($this->creditRefundForm([[$payment, 2000]], ['refund_date' => '2027-05-06']), 'back');
        [$line] = $this->bankLines([['2027-05-07', 5000]]);
        $reasons = [];

        try {
            $this->voidIt($payment, '2027-05-07');
        } catch (Refused $refused) {
            $reasons = $refused->reasons();
        }

        $this->assertNotSame([], $reasons);
        $this->assertChangesNothing($reasons, fn () => $this->bankReturns($line, $payment));
        $this->assertFalse(ReturnedPayments::isTakingBack($payment->entry_id), 'the pass ends with the void, refused or not');
        $this->voidIt($refund, '2027-05-07');
        $this->assertSame('returned', $this->bankReturns($line, $payment)->made);
        $this->assertTheBooksCheck();
    }

    /** One that left before the bank start was settled by it, and comes back after. */
    public function test_a_payment_settled_at_the_start_is_returned_after_it(): void
    {
        $payment = $this->paidBills(date: '2027-05-02');
        app(BankStarts::class)->takeOff((int) DB::table('bank_starts')->max('id'), 'Again');
        $this->giveStart($this->startForm(['start_date' => '2027-05-03']), 'again');
        $this->assertChangesNothing(['entry_settled'], fn () => $this->voidIt($payment));
        [$line] = $this->bankLines([['2027-05-06', 5000]]);
        $this->assertSame('returned', $this->bankReturns($line, $payment)->made);
        $this->assertTheBooksCheck();
    }

    /** The two kinds of payment have ids of their own: the pass for one is none for the other of the same number. */
    public function test_the_pass_is_for_the_one_payment_and_its_kind(): void
    {
        [$theirs, $payment] = [$this->payment(code: '1010'), $this->paidBills()];
        $this->assertSame($theirs->id, $payment->id);
        [$out, $back, $backToo] = $this->bankLines([['2027-05-05', -5000], ['2027-05-07', 5000], ['2027-05-07', -10000]]);
        $this->makeMatch($this->matchForm([$out], [$this->lineOn($payment->entry_id)]));
        $seen = [];
        LedgerEntry::created(function () use ($payment, $theirs, &$seen): void {
            $seen[] = [ReturnedPayments::isReturning($theirs->id), ReturnedPayments::isTakingBack($payment->entry_id), ReturnedPayments::isTakingBack($theirs->entry_id)];
        });
        $this->bankReturns($back, $payment);
        app(ReturnedPayments::class)->record($backToo, $theirs, 0);
        $this->assertSame([[false, true, false], [true, false, true]], $seen);
        $this->assertFalse(ReturnedPayments::isTakingBack($payment->entry_id));
        $this->assertTheBooksCheck();
    }

    public function test_a_return_joins_the_callers_transaction(): void
    {
        $payment = $this->paidBills();
        [$line] = $this->bankLines([['2027-05-07', 5000]]);
        $before = $this->digestOfTheBank();

        try {
            DB::transaction(function () use ($line, $payment): void {
                $this->assertTrue($this->bankReturns($line, $payment)->wasRecentlyCreated);

                throw new RuntimeException('The caller changed its mind.');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertTrue($this->bankReturns($line, $payment)->wasRecentlyCreated);
    }

    // ---- The bank's check ---------------------------------------------------------------------------------------

    /** Written straight into the tables, as BankCheckTest does. */
    public function test_the_banks_check_reads_the_two_kinds_and_a_return(): void
    {
        [$payment, $other] = [$this->paidBills(), $this->paidBills()];
        [$line, $second, $back, $third] = $this->bankLines([['2027-05-05', -5000], ['2027-05-05', -5000], ['2027-05-08', 5000], ['2027-05-05', -5000]]);
        $write = function (BankLine $of, int $money, string $made, string $type, int $document): void {
            $id = DB::table('bank_matches')->insertGetId(['account_id' => $of->account_id, 'made' => $made, 'document_type' => $type, 'document_id' => $document, 'request_key' => bin2hex(random_bytes(16)), 'matched_at' => '2027-05-10 12:00:00', 'matched_by' => 1]);
            DB::table('bank_match_lines')->insert(['bank_match_id' => $id, 'bank_line_id' => $of->id, 'amount_minor' => $of->amount_minor]);
            DB::table('bank_match_lines')->insert(['bank_match_id' => $id, 'ledger_line_id' => $money, 'amount_minor' => $of->amount_minor]);
        };
        $says = static fn (): array => array_column(app(BankCheck::class)->run(), 'sentence');
        $write($line, $this->lineOn($payment->entry_id)->id, 'recorded', 'bill_payment', $payment->id);
        $this->assertSame([], $says());
        $write($second, $this->lineOn($other->entry_id)->id, 'recorded', 'bill_payment', 99);
        $this->assertStringContainsString('Bank match 2 names a document that is not there.', implode("\n", $says()));

        // One void already when a match that says it recorded it is written, with no return behind it.
        $voided = $this->paidBills();
        $void = $this->voidIt($voided, '2027-05-07');
        $write($third, $this->lineOn($voided->entry_id)->id, 'recorded', 'bill_payment', $voided->id);
        $this->assertStringContainsString("Bank match 3 stands, but what it recorded from the bank's line is void, and the bank did not return it.", implode("\n", $says()));
        $write($back, $this->lineOn($void->reversal_entry_id)->id, 'returned', 'void', $void->id);
        $said = implode("\n", $says());
        $this->assertStringNotContainsString('Bank match 3 ', $said, 'the bank returned it');
        $this->assertStringContainsString("Bank match 4 names what is not dated as the bank's line is.", $said);
    }

    // ---- No page yet --------------------------------------------------------------------------------------------

    public function test_neither_kind_is_on_a_page(): void
    {
        [$out, $in] = $this->bankLines([['2027-05-06', -5000], ['2027-05-06', 2000]]);
        $this->fieldsOfBills(RecordAs::BillPayment, -5000);

        foreach ([[$out, RecordAs::BillPayment], [$in, RecordAs::VendorCreditRefund]] as [$line, $kind]) {
            $this->assertFalse(RecordWords::hasPage($kind));
            $address = route('bank.record', [$line, $kind->value]);
            $this->get($address)->assertNotFound();
            $this->post($address, ['action' => 'record', 'attempt' => '0'])->assertNotFound();
            $this->get(route('bank.account', $line->account_id))->assertOk()->assertSee(route('bank.record', [$line, 'transfer']), false)->assertDontSee($address, false);
        }

        $this->assertSame(0, BankMatch::query()->count());

        foreach (array_filter(RecordAs::cases(), static fn (RecordAs $kind): bool => ! in_array($kind, [RecordAs::BillPayment, RecordAs::VendorCreditRefund], true)) as $kind) {
            $this->assertTrue(RecordWords::hasPage($kind));
        }
    }
}
