<?php

namespace Tests\Feature\Expenses;

use App\Expenses\ExpenseVoids;
use App\Ledger\Balances;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\Transfer;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysLarkspurExpenses;
use Tests\TestCase;

/**
 * "Voids restore every balance" (the expenses plan's "Done when"), document by
 * document: the expenses fixture is replayed once, and then each of its
 * expenses, refunds, tax payments and transfers is voided on its own, inside a
 * transaction that is rolled back, and the balance of every account on every
 * month end is compared with the books without that document. Those are worked
 * out from the fixture's own files alone: the trial balance expected.json
 * writes for the month end, less the lines it writes for the document's entry.
 *
 * Each is voided twice over: with the books closed through June as the fixture
 * leaves them, on the first open day, so the closed month ends stay as they
 * were; and with the books opened again, on the document's own date.
 *
 * Three documents cannot simply be voided, and the refusal is checked instead:
 * two are void already, and one has a refund standing. That one is voided
 * after its refund, and both are then out of the books.
 */
class ExpensesFixtureVoidsTest extends TestCase
{
    use ReplaysLarkspurExpenses;
    use RunsOnEngines;

    /** The documents whose void is refused, and why. */
    private const REFUSED = [
        'expense 4' => Reasons::REFUND_NAMES_EXPENSE, // Refund 7 gives part of it back and stands.
        'expense 8' => Reasons::ALREADY_VOID, // Voided on July 2, 2027.
        'expense 13' => Reasons::ALREADY_VOID, // Voided on June 4, 2027 and entered again.
    ];

    /** @var array<int, string> each account's code, by id */
    private array $codes = [];

    public function test_voiding_any_document_leaves_every_account_as_if_it_had_never_been(): void
    {
        $this->replayLarkspurExpenses();
        $this->codes = LedgerAccount::query()->pluck('code', 'id')->all();
        $expected = self::expensesExpected();
        $entries = array_column($expected['entries'], null, 'number');
        $documents = [];

        foreach ([[$expected['expenses'], Expense::DOCUMENT_TYPE], [$expected['transfers'], Transfer::DOCUMENT_TYPE]] as [$rows, $type]) {
            foreach ($rows as $row) {
                $documents["{$type} {$row['id']}"] = ['type' => $type, 'id' => $row['id'], 'date' => $row['date'], 'lines' => $entries[$row['entry']]['lines']];
            }
        }

        $this->assertCount(25, $documents);
        $this->assertBalances($expected['trial_balances'], [], null, 'before any void');
        $voided = 0;
        $refused = [];

        foreach ($documents as $name => $document) {
            if (isset(self::REFUSED[$name])) {
                $refused[$name] = $this->refusalOf($document, '2027-07-27');

                continue;
            }

            // The books are closed through June 30, 2027.
            $firstOpen = max($document['date'], '2027-07-01');
            $this->undone(function () use ($document, $firstOpen, $expected, $name): void {
                $this->void($document, $firstOpen);
                $this->assertBalances($expected['trial_balances'], [$document], $firstOpen, "{$name}, voided on {$firstOpen}");
            });

            $this->undone(function () use ($document, $expected, $name): void {
                app(Lock::class)->reopen('2027-04-30', 'To void on its own date');
                $this->void($document, $document['date']);
                $this->assertBalances($expected['trial_balances'], [$document], $document['date'], "{$name}, voided on its own date");
            });
            $voided++;
        }

        $this->assertSame(self::REFUSED, $refused);
        $this->assertSame(22, $voided);

        // Expense 4 after Refund 7, on the refund's date, the first day it may be: both are out of the books.
        $this->undone(function () use ($documents, $expected): void {
            [$expense, $refund] = [$documents['expense 4'], $documents['expense 7']];
            app(Lock::class)->reopen('2027-04-30', 'To void on its own date');
            $this->void($refund, $refund['date']);
            $this->void($expense, $refund['date']);
            $this->assertBalances($expected['trial_balances'], [$expense, $refund], $refund['date'], 'Expense 4 and its refund');
        });

        $this->assertBalances($expected['trial_balances'], [], null, 'after all of it was undone');
    }

    /** @param array<string, mixed> $document */
    private function void(array $document, string $date): void
    {
        $key = md5("void {$document['type']} {$document['id']}");
        $document['type'] === Transfer::DOCUMENT_TYPE
            ? app(ExpenseVoids::class)->voidTransfer($document['id'], $date, 'For this test', $key)
            : app(ExpenseVoids::class)->voidExpense($document['id'], $date, 'For this test', $key);
    }

    /** @param array<string, mixed> $document */
    private function refusalOf(array $document, string $date): string
    {
        $before = DB::table('ledger_entries')->count();

        try {
            $this->void($document, $date);
        } catch (Refused $refused) {
            $this->assertCount(1, $refused->reasons());
            $this->assertSame($before, DB::table('ledger_entries')->count());

            return $refused->reasons()[0];
        }

        $this->fail("The void of {$document['type']} {$document['id']} should have been refused.");
    }

    /** Do it and roll it back, so each document is voided in the same books. */
    private function undone(\Closure $do): void
    {
        DB::beginTransaction();

        try {
            $do();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Every account's balance on every month end of the fixture, and on the
     * one after its last, is the fixture's less the documents taken out, from
     * the day of their void on.
     *
     * @param  array<string, array{rows: list<array{code: string, debit: int, credit: int}>}>  $trialBalances
     * @param  list<array<string, mixed>>  $without
     */
    private function assertBalances(array $trialBalances, array $without, ?string $voidDate, string $what): void
    {
        // Nothing is posted after the fixture's last month end.
        $trialBalances[Dates::monthEnd(Dates::addDays((string) array_key_last($trialBalances), 1))] = end($trialBalances);

        foreach ($trialBalances as $date => $trialBalance) {
            $want = [];

            foreach ($trialBalance['rows'] as $row) {
                $want[$row['code']] = $row['debit'] - $row['credit'];
            }

            foreach ($voidDate !== null && $date >= $voidDate ? $without : [] as $document) {
                foreach ($document['lines'] as $line) {
                    $want[$line['account']] = ($want[$line['account']] ?? 0) - ($line['debit'] - $line['credit']);
                }
            }

            $got = [];

            foreach (app(Balances::class)->trialBalance($date) as $id => $balance) {
                $got[$this->codes[$id]] = $balance->minor();
            }

            // An account at zero may be listed or not.
            $want = array_filter($want);
            $got = array_filter($got);
            ksort($want);
            ksort($got);
            $this->assertSame($want, $got, "{$what}: every account on {$date}");
        }
    }
}
