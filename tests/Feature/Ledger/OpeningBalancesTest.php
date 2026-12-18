<?php

namespace Tests\Feature\Ledger;

use Anvil\Core\Money;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Source;
use App\Models\LedgerEntry;
use App\Opening\OpeningBalances;
use App\Opening\OpeningCsv;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * Opening balances (order step 9): the form's service with its two totals,
 * its difference and the opening balance equity line it offers, the
 * trial-balance CSV with its preview and refused rows, and the posted state
 * with its correction rule. Larkspur's opening balances, entered by hand
 * without the equity line and by CSV, post an entry whose lines are OB-0001's.
 */
class OpeningBalancesTest extends TestCase
{
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
        $this->stepOn('2026-01-01');
    }

    /** @return list<array{account: string, amount: int, contact?: string}> OB-0001's lines as the fixture gives them */
    private static function ob0001(): array
    {
        return self::larkspurYear()['entries'][0]['lines'];
    }

    /** @return list<array{0: string, 1: int, 2: string|null}> an entry's lines as code, amount, contact key */
    private function linesOf(LedgerEntry $entry): array
    {
        $codes = array_flip($this->accountIds);
        $contacts = array_flip($this->contactIds);

        return DB::table('ledger_lines')->where('entry_id', $entry->id)->orderBy('line_no')->get()
            ->map(static fn (object $line): array => [(string) $codes[(int) $line->account_id], (int) $line->amount_minor, $line->contact_id === null ? null : $contacts[(int) $line->contact_id]])
            ->all();
    }

    /** @return list<array{0: string, 1: int, 2: string|null}> */
    private static function wanted(): array
    {
        return array_map(static fn (array $line): array => [$line['account'], $line['amount'], $line['contact'] ?? null], self::ob0001());
    }

    /** The fixture's opening balances as a trial-balance file, without the equity line unless asked. */
    private function csv(bool $withEquity = false, ?\Closure $change = null): string
    {
        $names = array_column(self::larkspurYear()['contacts'], 'name', 'key');
        $rows = ['Account,Debit,Credit,Contact'];

        foreach (self::ob0001() as $line) {
            if ($line['account'] === '3900' && ! $withEquity) {
                continue;
            }

            $amount = Money::ofMinor(abs($line['amount']))->toPlainString();
            $row = [$line['account'], $line['amount'] > 0 ? $amount : '', $line['amount'] < 0 ? $amount : '', isset($line['contact']) ? $names[$line['contact']] : ''];
            $rows[] = implode(',', $change === null ? $row : $change($row));
        }

        return implode("\r\n", $rows)."\r\n";
    }

    /** @return array{0: list<string>, 1: string} */
    private function refusedBy(\Closure $attempt): array
    {
        $before = [DB::table('ledger_entries')->count(), DB::table('activity_history')->count()];

        try {
            $attempt();
        } catch (Refused $refused) {
            $this->assertSame($before, [DB::table('ledger_entries')->count(), DB::table('activity_history')->count()], 'a refusal writes nothing');

            return [$refused->reasons(), $refused->getMessage()];
        }

        $this->fail('It was not refused.');
    }

    public function test_the_form_shows_the_difference_offers_opening_balance_equity_and_posts_ob_0001(): void
    {
        $opening = app(OpeningBalances::class);
        $lines = $this->larkspurLines(array_slice(self::ob0001(), 0, -1));

        $totals = $opening->totals($lines);
        $this->assertSame(['44255.55', '12887.95', '31367.60'], [$totals->debits->toPlainString(), $totals->credits->toPlainString(), $totals->difference->toPlainString()]);
        $this->assertFalse($totals->isBalanced());
        $this->assertSame('3900', (string) $totals->offerAccount?->code);
        $this->assertSame(-3136760, $totals->offer?->amountMinor);

        // BM37, in the mockup's words (whose figure is the fixture's 3900 line).
        $this->assertSame('The lines don\'t balance: credits are $31,367.60 short. Put the difference in 3900 Opening balance equity, or correct the lines.', $totals->sentence());
        [$reasons, $message] = $this->refusedBy(static fn () => $opening->enter('2026-01-01', $lines, 'Opening balances moved in from the spreadsheet'));
        $this->assertSame([Reasons::UNBALANCED], $reasons);
        $this->assertSame($totals->sentence(), $message);

        // The difference chosen must be the one the lines leave.
        $this->assertSame([Reasons::DIFFERENCE_CHANGED], $this->refusedBy(static fn () => $opening->enter('2026-01-01', $lines, 'x', Money::ofMinor(100)))[0]);

        $entry = $opening->enter('2026-01-01', $lines, 'Opening balances moved in from the spreadsheet', $totals->difference);
        $this->assertSame('OB-0001', $entry->number);
        $this->assertSame(self::wanted(), $this->linesOf($entry));
        $this->assertSame('Balanced: debits equal credits.', $opening->totals($this->larkspurLines(self::ob0001()))->sentence());

        // The same again is a retry; anything else is opening_entry_exists.
        $this->assertSame($entry->id, $opening->enter('2026-01-01', $this->larkspurLines(self::ob0001()), 'Opening balances moved in from the spreadsheet')->id);
        $this->assertSame([[Reasons::OPENING_ENTRY_EXISTS], 'The books already have an opening entry, OB-0001, dated January 1, 2026. Correct it instead of entering another.'], $this->refusedBy(fn () => $opening->enter('2026-01-01', $this->larkspurLines(array_reverse(self::ob0001())))));
    }

    public function test_the_trial_balance_csv_posts_ob_0001_with_the_equity_line_offered_or_in_the_file(): void
    {
        $file = $this->csv();
        $read = app(OpeningCsv::class)->preview($file);
        $this->assertSame(0, LedgerEntry::query()->count(), 'a preview writes nothing');
        $this->assertTrue($read['preview']->isReady());
        $this->assertCount(10, $read['lines']);
        $this->assertSame('31367.60', $read['totals']->difference->toPlainString());

        $entry = app(OpeningCsv::class)->enter($file, '2026-01-01', 'Opening balances moved in from the spreadsheet', $read['totals']->difference);
        $this->assertSame(self::wanted(), $this->linesOf($entry));
    }

    public function test_the_csv_matches_accounts_by_name_and_reads_a_file_with_the_equity_line(): void
    {
        $names = array_column(self::larkspurYear()['accounts'], 'name', 'code');
        $file = $this->csv(true, static function (array $row) use ($names): array {
            $row[0] = '"'.$names[$row[0]].'"';

            return $row;
        });

        $read = app(OpeningCsv::class)->preview($file);
        $this->assertSame(['name'], array_values(array_unique(array_map(static fn ($row): string => $row->values['matched_by'], $read['preview']->rows))));
        $this->assertTrue($read['totals']->isBalanced());
        $this->assertSame(self::wanted(), $this->linesOf(app(OpeningCsv::class)->enter($file, '2026-01-01')));
    }

    public function test_each_refused_row_names_its_reason_and_nothing_is_posted(): void
    {
        // BM38: row 5 (the second receivable) without its customer.
        $file = $this->csv(true, static fn (array $row): array => $row[0] === '1200' && $row[3] === 'Tamsin Okafor' ? [$row[0], $row[1], $row[2], ''] : $row);
        $read = app(OpeningCsv::class)->preview($file);
        $this->assertSame([5], array_map(static fn ($row): int => $row->row, $read['preview']->refused()));
        $this->assertSame('Row 5 is on 1200 Accounts receivable and names no customer. Add the customer in the file\'s contact column and upload it again.', $read['preview']->refused()[0]->refusals[0]->sentence);
        $this->assertSame([[Reasons::CONTACT_REQUIRED], 'Row 5 is on 1200 Accounts receivable and names no customer. Add the customer in the file\'s contact column and upload it again.'], $this->refusedBy(static fn () => app(OpeningCsv::class)->enter($file, '2026-01-01')));

        $bad = "Account,Debit,Credit,Contact\r\n"
            ."6999,10.00,,\r\n"                       // row 2: unknown_account
            ."1010,10.00,5.00,\r\n"                   // row 3: debit_and_credit
            ."1010,ten,,\r\n"                         // row 4: amount_invalid
            ."1010,,,\r\n"                            // row 5: zero_amount
            ."1200,10.00,,Nobody Known\r\n"           // row 6: unknown_contact
            ."6110,10.00,,\r\n"                       // row 7: retired_account (retired February 1, 2026; today is later)
            ."1010,-5.00,,\r\n";                      // row 8: amount_invalid, below zero
        $this->travelTo('2026-03-01 12:00:00');
        $read = app(OpeningCsv::class)->preview($bad);
        $this->assertSame(
            [2 => [Reasons::UNKNOWN_ACCOUNT], 3 => [Reasons::DEBIT_AND_CREDIT], 4 => [Reasons::AMOUNT_INVALID], 5 => [Reasons::ZERO_AMOUNT], 6 => [Reasons::UNKNOWN_CONTACT], 7 => [Reasons::RETIRED_ACCOUNT], 8 => [Reasons::AMOUNT_INVALID]],
            collect($read['preview']->refused())->mapWithKeys(static fn ($row): array => [$row->row => array_map(static fn ($refusal): string => $refusal->reason, $row->refusals)])->all(),
        );
        $this->assertSame('Row 2 names account 6999, which isn\'t in the chart of accounts.', $read['preview']->refused()[0]->refusals[0]->sentence);
        $this->assertSame('6110 Trade show fees was retired on February 1, 2026. Choose another account.', $read['preview']->refused()[5]->refusals[0]->sentence);
        $this->assertSame([], $read['lines']);
        $this->assertSame([Reasons::FILE_UNREADABLE], $this->refusedBy(static fn () => app(OpeningCsv::class)->enter("Code,Name\r\n1010,Checking\r\n", '2026-01-01'))[0]);
    }

    public function test_the_opening_entry_is_corrected_while_its_date_is_open_and_never_after(): void
    {
        $opening = app(OpeningBalances::class);
        $this->assertSame(['entry' => null, 'start_date' => null, 'correctable' => false, 'refusal' => null], $opening->state());
        $this->assertSame([Reasons::NO_OPENING_ENTRY], $this->refusedBy(fn () => $opening->correct('2026-01-01', $this->larkspurLines(self::ob0001())))[0]);

        $first = $opening->enter('2026-01-01', $this->larkspurLines(self::ob0001()), 'Opening balances moved in from the spreadsheet');
        $this->assertTrue($opening->state()['correctable']);

        // The same lines again change nothing.
        $this->assertSame($first->id, $opening->correct('2026-01-01', $this->larkspurLines(self::ob0001()))->id);

        // Corrected: Checking was $100.00 more, against opening balance equity.
        $lines = self::ob0001();
        $lines[0]['amount'] += 10000;
        $lines[10]['amount'] -= 10000;
        $this->stepOn('2026-01-05');
        $second = $opening->correct('2026-01-01', $this->larkspurLines($lines));
        $this->assertSame('OB-0002', $second->number);
        $this->assertNotNull($first->fresh()?->reversedBy);
        $this->assertSame($second->id, $opening->state()['entry']?->id);

        // A start date after an entry already posted is refused (J-0001 is OB-0001's reversal, which goes with it).
        app(Posting::class)->post(new EntryInput(new Source('journal_draft', 1, 'posted'), '2026-01-02', 'Rent', 'journal', [new LineInput($this->accountIds['6010'], 85000, $this->contactIds['cedar']), new LineInput($this->accountIds['1010'], -85000)]));
        $this->assertSame([[Reasons::ENTRIES_BEFORE_START], 'J-0002 is dated January 2, 2026, before the start date January 3, 2026. The start date must be on or before the first entry.'], $this->refusedBy(fn () => $opening->correct('2026-01-03', $this->larkspurLines(self::ob0001()))));

        // Closed through January 31, 2026: BM39, said before anyone tries, and refused if they do.
        $this->stepOn('2026-02-02');
        app(Lock::class)->close('2026-01-31');
        $state = $opening->state();
        $this->assertFalse($state['correctable']);
        $this->assertSame('January 1, 2026 is in closed books (closed through January 31, 2026), so the opening entry can\'t be reversed now. Correct an opening balance with an ordinary journal entry, dated in open books.', $state['refusal']?->sentence);
        $this->assertSame([Reasons::OPENING_ENTRY_LOCKED], $this->refusedBy(fn () => $opening->correct('2026-01-01', $this->larkspurLines(self::ob0001())))[0]);
    }
}
