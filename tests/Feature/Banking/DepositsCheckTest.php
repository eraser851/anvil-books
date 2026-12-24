<?php

namespace Tests\Feature\Banking;

use App\Banking\BankCheck;
use App\Ledger\EntryInput;
use App\Ledger\LedgerFault;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Source;
use App\Models\CustomerPayment;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesDeposits;
use Tests\TestCase;

/**
 * The deposits' part of anvil:ledger:check (BankCheck). Deposits, voids and a
 * return written as they should be pass (DepositsTest and the fixture run the
 * command on them); one written wrong straight into its tables, as the tables
 * allow and the service does not, is found and named. The wrong rows are
 * added, never changed: these tables are insert-only in the tests too.
 */
class DepositsCheckTest extends TestCase
{
    use MakesDeposits;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
    }

    /**
     * A deposit written straight into its tables: right for its lines, but for what is asked.
     *
     * @param  list<array{0: CustomerPayment|string, 1?: int}>  $lines  a payment or an account's code, and the amount (the payment's own when left out)
     * @param  array<string, mixed>  $row  what the deposit's row says instead
     * @param  list<array{0: string, 1: int}>|null  $posted  what the entry has instead: account codes and amounts
     * @param  array<string, mixed>  $entry  what the entry says instead: source, date
     * @param  bool  $matched  whether a return has the match it was made with
     */
    public function write(array $lines, array $row = [], ?array $posted = null, array $entry = [], bool $matched = true): int
    {
        $id = (int) DB::table('deposits')->max('id') + 1;
        $sign = ($row['kind'] ?? 'deposit') === 'return' ? -1 : 1;
        $lines = array_map(fn (array $line): array => [
            'customer_payment_id' => $line[0] instanceof CustomerPayment ? $line[0]->id : null,
            'account_id' => $line[2] ?? ($line[0] instanceof CustomerPayment ? $line[0]->account_id : $this->accountId($line[0])),
            'amount_minor' => $line[1] ?? $line[0]->amount_minor,
        ], $lines);
        $total = array_sum(array_column($lines, 'amount_minor'));
        $posted = $posted === null
            ? [new LineInput($this->accountId('1010'), $sign * ($row['amount_minor'] ?? $total)), ...array_map(static fn (array $line): LineInput => new LineInput($line['account_id'], -$sign * $line['amount_minor']), $lines)]
            : array_map(fn (array $line): LineInput => new LineInput($this->accountId($line[0]), $line[1]), $posted);
        $date = $row['deposit_date'] ?? '2027-05-05';
        $entry = app(Posting::class)->post(new EntryInput(new Source($entry['source'] ?? 'deposit', $id, 'made'), $entry['date'] ?? $date, 'A deposit', 'deposit', $posted));

        DB::table('deposits')->insert($row + [
            'id' => $id, 'kind' => 'deposit', 'account_id' => $this->accountId('1010'), 'deposit_date' => $date, 'amount_minor' => $total, 'memo' => null,
            'returned_payment_id' => null, 'entry_id' => $entry->id, 'request_key' => md5("wrong {$id}"), 'recorded_at' => '2027-05-10 12:00:00', 'recorded_by' => 1,
        ]);

        foreach ($lines as $index => $line) {
            DB::table('deposit_lines')->insert(['deposit_id' => $id, 'line_no' => $index + 1, 'memo' => null] + $line);
        }

        if (($row['kind'] ?? 'deposit') === 'return' && $matched) {
            // The match it was made with, taken off since.
            $match = DB::table('bank_matches')->insertGetId([
                'account_id' => $this->accountId('1010'), 'made' => 'returned', 'document_type' => 'deposit', 'document_id' => $id, 'request_key' => md5("wrong {$id}"), 'matched_at' => '2027-05-10 12:00:00', 'matched_by' => 1,
            ]);
            DB::table('bank_match_removals')->insert(['bank_match_id' => $match, 'reason' => 'Another line', 'removed_at' => '2027-05-10 12:00:00', 'removed_by' => 1]);
        }

        return $id;
    }

    public function test_deposits_written_right_have_no_fault(): void
    {
        $one = $this->payment();
        $this->voidPayment($one, '2027-05-09');
        $this->write([[$one], ['6030', -100]]);
        $this->write([['8010', 5]]);
        $this->write([['1050', 10000]], ['kind' => 'return', 'returned_payment_id' => $one->id, 'deposit_date' => '2027-05-09']);
        $this->assertSame([], app(BankCheck::class)->run());
        $this->assertSame(['deposits' => 2, 'returns' => 1], app(BankCheck::class)->depositCounts());
    }

    /** @return array<string, array{Closure(self): mixed, list<string>, string}> what is written wrong, the faults' codes, one sentence */
    public static function wrongDeposits(): array
    {
        $returned = static function (self $test, array $row = [], ?array $lines = null, bool $void = true, bool $deposited = true, bool $matched = true): void {
            $payment = $test->payment();

            // Voided before its deposit's rows are written: once they stand, only a payment the bank returned can be.
            if ($void) {
                $test->voidPayment($payment, '2027-05-09');
            }

            if ($deposited) {
                $test->write([[$payment]]);
            }

            $test->write($lines ?? [['1050', 10000]], $row + ['kind' => 'return', 'returned_payment_id' => $payment->id, 'deposit_date' => '2027-05-09'], matched: $matched);
        };

        return [
            'a payment in two that stand' => [static function (self $test): void {
                $payment = $test->payment();
                $test->write([[$payment]]);
                $test->write([[$payment]]);
            }, [BankCheck::DEPOSIT_TWICE], 'Deposits 1 and 2 both hold payment 1. A payment is in one deposit at most.'],
            'a payment twice in one' => [static function (self $test): void {
                $payment = $test->payment();
                $test->write([[$payment], [$payment]]);
            }, [BankCheck::DEPOSIT_TWICE], 'Deposit 1 holds payment 1 twice.'],
            'a payment out of a deposit voided later' => [static function (self $test): void {
                $payment = $test->payment();
                $test->voidDeposit($test->deposit($test->depositForm([$payment])), '2027-05-08');
                $test->write([[$payment]], ['deposit_date' => '2027-05-07']);
            }, [BankCheck::DEPOSIT_LINE], "Deposit 2: payment 1 was in another deposit until after this one's date."],
            'a payment straight into checking' => [static fn (self $test) => $test->write([[$test->payment(code: '1010')]], posted: [['1010', 10000], ['1010', -10000]]), [BankCheck::DEPOSIT_LINE], 'Deposit 1: payment 1 was received straight into a bank account, not into undeposited funds.'],
            'a payment out of another account' => [static fn (self $test) => $test->write([[$test->payment(), 10000, $test->accountId('4010')]]), [BankCheck::DEPOSIT_LINE], 'was received into another account than the line takes it from.'],
            'part of a payment' => [static fn (self $test) => $test->write([[$test->payment(), 9000]]), [BankCheck::DEPOSIT_LINE], 'Deposit 1: payment 1 is of $100.00, but the line says $90.00.'],
            'before the payment' => [static fn (self $test) => $test->write([[$test->payment()]], ['deposit_date' => '2027-05-02']), [BankCheck::DEPOSIT_LINE], "payment 1 was received after the deposit's date."],
            'a void payment' => [static function (self $test): void {
                $payment = $test->payment();
                $test->voidPayment($payment);
                $test->write([[$payment]]);
            }, [BankCheck::DEPOSIT_LINE], 'Deposit 1: payment 1 is void, and the bank did not return it.'],
            'another total than its lines' => [static fn (self $test) => $test->write([[$test->payment()]], ['amount_minor' => 9000], [['1010', 9000], ['1050', -9000]]), [BankCheck::DEPOSIT_UNEQUAL, BankCheck::DEPOSIT_ENTRY], 'Deposit 1 is of $90.00, but its lines add up to $100.00.'],
            'no lines' => [static fn (self $test) => $test->write([], ['amount_minor' => 500], [['1010', 500], ['8010', -500]]), [BankCheck::DEPOSIT_UNEQUAL, BankCheck::DEPOSIT_ENTRY], 'its lines add up to $0.00.'],
            'the bank not first' => [static fn (self $test) => $test->write([[$test->payment()]], posted: [['1050', -10000], ['1010', 10000]]), [BankCheck::DEPOSIT_ENTRY], "Deposit 1: its entry does not have the bank's account, by the whole amount, as its first line."],
            'another bank account in the entry' => [static fn (self $test) => $test->write([[$test->payment()]], posted: [['1020', 10000], ['1050', -10000]]), [BankCheck::DEPOSIT_ENTRY], "does not have the bank's account"],
            'payments netted in the entry' => [static fn (self $test) => $test->write([[$test->payment()], [$test->payment()]], posted: [['1010', 20000], ['1050', -20000]]), [BankCheck::DEPOSIT_ENTRY], 'does not have one line for each of its own, in their order.'],
            'the entry on another day' => [static fn (self $test) => $test->write([[$test->payment()]], entry: ['date' => '2027-05-06']), [BankCheck::DEPOSIT_ENTRY], 'Deposit 1: its entry has another date.'],
            'the entry of something else' => [static fn (self $test) => $test->write([[$test->payment()]], entry: ['source' => 'test']), [BankCheck::DEPOSIT_ENTRY], 'Deposit 1: its entry was posted from something else.'],
            'a kind there is not' => [static fn (self $test) => $test->write([['8010', 5]], ['kind' => 'cash']), [BankCheck::DEPOSIT_ENTRY], 'is of the kind "cash", which is neither a deposit nor a return.'],
            'a deposit that names a returned payment' => [static fn (self $test) => $test->write([['8010', 5]], ['returned_payment_id' => $test->payment()->id]), [BankCheck::RETURN_ROW], 'Deposit 1 names a returned payment, and only a return does.'],
            'a deposit voided under a return' => [static function (self $test) use ($returned): void {
                $returned($test);
                // Its void would have been refused; the return, read after it, then has no deposit to be of.
                $test->voidStraight(1);
            }, [BankCheck::RETURN_ROW], 'Return 2 is of payment 1, which is in no deposit that stands.'],
            'a void whose entry is another\'s' => [static function (self $test): void {
                $test->write([['8010', 5]]);
                $test->write([['8010', 5]]);
                $test->voidStraight(1, 2);
            }, [BankCheck::DEPOSIT_VOID, BankCheck::DEPOSIT_VOID], 'Deposit 1 has a void whose entry is not the reversal of its own.'],
            'a return of no payment' => [static fn (self $test) => $test->write([['1050', 10000]], ['kind' => 'return']), [BankCheck::RETURN_ROW], 'Return 1 does not name the payment the bank returned.'],
            'a return with the payment on its line' => [static function (self $test): void {
                $payment = $test->payment();
                $test->voidPayment($payment, '2027-05-09');
                $test->write([[$payment]]);
                $test->write([[$payment]], ['kind' => 'return', 'returned_payment_id' => $payment->id, 'deposit_date' => '2027-05-09']);
            }, [BankCheck::RETURN_ROW], 'Return 2 does not have one line, naming no payment on it.'],
            'a return of part' => [static fn (self $test) => $returned($test, lines: [['1050', 9000]]), [BankCheck::RETURN_ROW], 'Return 2 is not of the whole of payment 1.'],
            'a return onto another account' => [static fn (self $test) => $returned($test, lines: [['4010', 10000]]), [BankCheck::RETURN_ROW], 'puts payment 1 back on another account'],
            'a return of a payment in no deposit' => [static fn (self $test) => $returned($test, deposited: false), [BankCheck::RETURN_ROW], 'is of payment 1, which is in no deposit that stands.'],
            'a return whose payment is not void' => [static fn (self $test) => $returned($test, void: false), [BankCheck::RETURN_ROW], "is of payment 1, which was not voided on the return's date."],
            'a return on another day than the void' => [static fn (self $test) => $returned($test, ['deposit_date' => '2027-05-10']), [BankCheck::RETURN_ROW], "was not voided on the return's date."],
            'a return before the deposit' => [static function (self $test): void {
                $payment = $test->payment();
                $test->voidPayment($payment, '2027-05-04');
                $test->write([[$payment]]);
                $test->write([['1050', 10000]], ['kind' => 'return', 'returned_payment_id' => $payment->id, 'deposit_date' => '2027-05-04']);
            }, [BankCheck::RETURN_ROW], "Return 2 is of payment 1, which was deposited after the return's date."],
            'a return no match was made with' => [static fn (self $test) => $returned($test, matched: false), [BankCheck::RETURN_ROW], "Return 2 was never matched to the bank's line it was made from."],
            'two returns of one payment' => [static function (self $test) use ($returned): void {
                $returned($test);
                $test->write([['1050', 10000]], ['kind' => 'return', 'returned_payment_id' => 1, 'deposit_date' => '2027-05-09']);
            }, [BankCheck::RETURN_ROW], 'Return 3 is of payment 1, which return 2 is of already.'],
            'a return that was voided' => [static function (self $test) use ($returned): void {
                $returned($test);
                $test->voidStraight(2);
            }, [BankCheck::DEPOSIT_VOID], 'Return 2 was voided, and a return never is.'],
        ];
    }

    /** A void of a deposit written straight into the tables, with the reversal of its own entry or of another's. */
    public function voidStraight(int $deposit, ?int $entryOf = null): void
    {
        $entry = (int) DB::table('deposits')->where('id', $entryOf ?? $deposit)->value('entry_id');
        $lines = DB::table('ledger_lines')->where('entry_id', $entry)->orderBy('line_no')->get();
        $reversal = DB::table('ledger_entries')->insertGetId([
            'number' => 'J-9901', 'entry_date' => '2027-05-10', 'kind' => 'reversal', 'source_type' => 'ledger_entry', 'source_id' => $entry, 'source_event' => 'reversed',
            'memo' => 'A void', 'reverses_entry_id' => $entry, 'posted_at' => '2027-05-10 12:00:00', 'posted_by' => 1, 'fingerprint' => str_repeat('d', 64),
        ]);

        foreach ($lines as $line) {
            DB::table('ledger_lines')->insert(['entry_id' => $reversal, 'line_no' => $line->line_no, 'account_id' => $line->account_id, 'amount_minor' => -$line->amount_minor, 'entry_date' => '2027-05-10']);
        }

        DB::table('voids')->insert([
            'document_type' => 'deposit', 'document_id' => $deposit, 'void_date' => '2027-05-10', 'reason' => 'By hand', 'reversal_entry_id' => $reversal,
            'request_key' => md5('straight'), 'voided_at' => '2027-05-10 12:00:00', 'voided_by' => 1,
        ]);
    }

    /**
     * @param  Closure(self): mixed  $write
     * @param  list<string>  $codes
     */
    #[DataProvider('wrongDeposits')]
    public function test_a_deposit_written_wrong_is_found_and_named(Closure $write, array $codes, string $named): void
    {
        $write($this);
        $faults = app(BankCheck::class)->run();
        $this->assertSame($codes, array_map(static fn (LedgerFault $fault): string => $fault->code, $faults), implode(' ', array_map(static fn (LedgerFault $fault): string => $fault->sentence, $faults)));
        $this->assertStringContainsString($named, implode(' ', array_map(static fn (LedgerFault $fault): string => $fault->sentence, $faults)));

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString("FAULT ({$codes[0]}): ", $output);
    }
}
