<?php

namespace Tests\Feature\Banking;

use App\Banking\BankImports;
use App\Banking\BankMatches;
use App\Banking\BankStarts;
use App\Banking\BankSuggestions;
use App\Banking\SuggestedLine;
use App\Invoicing\CustomerPayments;
use App\Invoicing\InvoicingSettings;
use App\Models\BankLine;
use App\Models\BankStart;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\LedgerLine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MatchesBankLines;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * What is suggested for a bank line (App\Banking\BankSuggestions): the days
 * and the amount, check numbers, groups, two answers shown as two, what is
 * never suggested, and what reading it costs. The books are those of
 * RecordsExpenses on May 10, 2027, with checking started on April 30.
 */
class BankSuggestionsTest extends TestCase
{
    use MatchesBankLines;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    private BankStart $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->start = $this->giveStart($this->startForm());
    }

    /** An expense paid from checking by check. */
    private function check(string $date, int $amount, ?string $number, string $method = 'check'): LedgerLine
    {
        $expense = $this->recordExpense($this->expenseForm(['expense_date' => $date, 'account_id' => $this->accountId('1010'), 'amount_minor' => $amount, 'method' => $method, 'reference' => $number]), "check {$date} {$amount} {$number} {$method}");

        return $this->moneyOf($expense);
    }

    private function moneyOf(Expense $expense): LedgerLine
    {
        return LedgerLine::query()->where('entry_id', $expense->entry_id)->where('line_no', 1)->firstOrFail();
    }

    public function test_an_equal_amount_within_seven_days_either_way(): void
    {
        [$bank] = $this->bankLines([['2027-05-09', -2500]]);
        $this->assertSame([$bank->id => []], $this->suggested());

        $this->moneyLine('2027-05-01', -2500);
        $this->moneyLine('2027-05-17', -2500);
        $this->moneyLine('2027-05-09', -2499);
        $this->moneyLine('2027-05-09', 2500);
        $this->moneyLine('2027-05-09', -2500, '1020');
        $this->assertSame([$bank->id => []], $this->suggested(), 'eight days, a cent, the other way, another account');

        $before = $this->moneyLine('2027-05-02', -2500);
        $this->assertSame([$bank->id => [[[$bank->id], [$before->id], [], 'amount', true]]], $this->suggested());

        // A second one: both are shown, by date, and neither is the only one.
        $after = $this->moneyLine('2027-05-16', -2500);
        $this->assertSame([$bank->id => [[[$bank->id], [$before->id], [], 'amount', false], [[$bank->id], [$after->id], [], 'amount', false]]], $this->suggested());
        $this->assertSame([], app(BankSuggestions::class)->read($bank->account_id)->toConfirm());
    }

    public function test_one_line_in_the_books_for_two_bank_lines_is_the_only_answer_of_neither(): void
    {
        [$one, $two] = $this->bankLines([['2027-05-05', -750], ['2027-05-06', -750]]);
        $money = $this->moneyLine('2027-05-05', -750);

        $this->assertSame([
            $one->id => [[[$one->id], [$money->id], [], 'amount', false]],
            $two->id => [[[$two->id], [$money->id], [], 'amount', false]],
        ], $this->suggested());
    }

    public function test_check_numbers_reach_further_and_rule_out(): void
    {
        [$bank, $noNumber, $padded] = $this->bankLines([['2027-10-20', -85000, 'CHECK', '1205'], ['2027-10-20', -85000, 'WITHDRAWAL'], ['2027-10-20', -7000, 'CHECK', '0001300']]);
        $exactly = $this->check('2027-05-03', 7000, '#1300');
        $old = $this->check('2027-05-05', 85000, '1205');
        $this->travelTo('2027-10-25 12:00:00');
        $this->assertSame(168, (int) Carbon::parse('2027-05-05')->diffInDays('2027-10-20'));
        $near = $this->check('2027-10-18', 85000, '1206');
        $bare = $this->check('2027-10-19', 85000, null);

        $told = $this->suggested();
        // 1205 is 168 days old and has its number; 1206 is two days old and has another; the third has none.
        $this->assertSame([[[$bank->id], [$old->id], [], 'check_number', false], [[$bank->id], [$bare->id], [], 'amount', false]], $told[$bank->id]);
        $this->assertSame([[[$noNumber->id], [$near->id], [], 'amount', false], [[$noNumber->id], [$bare->id], [], 'amount', false]], $told[$noNumber->id]);
        $this->assertSame([[[$padded->id], [$exactly->id], [], 'check_number', true]], $told[$padded->id], 'written another way; 170 days');

        // A person may match two numbers that differ.
        $this->assertNotNull($this->makeMatch($this->matchForm([$bank], [$near]))->id);
        $this->assertSame([[[$noNumber->id], [$bare->id], [], 'amount', true]], $this->suggested()[$noNumber->id]);
    }

    public function test_the_same_number_after_180_days_and_numbers_that_are_not_a_checks(): void
    {
        $this->travelTo('2027-11-20 12:00:00');
        [$at180, $at181, $in, $transfer] = $this->bankLines([['2027-11-10', -100, 'CHECK', '7'], ['2027-11-11', -200, 'CHECK', '8'], ['2027-11-10', 300, 'DEPOSIT', '55'], ['2027-11-10', -400, 'CHECK', '9']]);
        $this->assertSame(180, (int) Carbon::parse('2027-05-14')->diffInDays('2027-11-10'));
        $old = $this->check('2027-05-14', 100, '7');
        $this->check('2027-05-14', 200, '8');
        // A deposit slip's number is no check of ours, and a reference on what was not paid by check is no check's number.
        $paidIn = $this->moneyLine('2027-11-10', 300);
        $card = $this->check('2027-11-10', 400, '1234', 'debit_card');

        $this->assertSame([
            $at180->id => [[[$at180->id], [$old->id], [], 'check_number', true]],
            $in->id => [[[$in->id], [$paidIn->id], [], 'amount', true]],
            $transfer->id => [[[$transfer->id], [$card->id], [], 'amount', true]],
            $at181->id => [],
        ], $this->suggested());
    }

    public function test_the_items_of_the_bank_start(): void
    {
        app(BankStarts::class)->takeOff($this->start);
        $check = $this->moneyLine('2027-04-28', -85000);
        $start = $this->giveStart($this->startForm(['outstanding' => [$check->id]]), 'with items');
        $item = $start->items->sole();
        [$cashed] = $this->bankLines([['2027-05-03', -85000]]);

        $this->assertSame([
            $cashed->id => [[[$cashed->id], [], [$item->id], 'amount', true]],
        ], $this->suggested(), 'never by the ledger line, and nothing that was settled');

        $this->makeMatch($this->matchForm([$cashed], [$item]));
        $this->assertSame([], $this->suggested());
    }

    public function test_an_item_from_before_the_books_by_its_number(): void
    {
        app(BankStarts::class)->takeOff($this->start);
        $start = $this->giveStart($this->startForm(['start_date' => '2026-01-31', 'old_items' => [
            ['date' => '2025-12-22', 'number' => '988', 'amount_minor' => -4000], ['date' => '2025-12-22', 'number' => null, 'amount_minor' => -5000],
        ]]), 'early');
        $old = $start->items->first();
        [$cashed, $other, $unnumbered] = $this->bankLines([['2026-03-01', -4000, 'CHECK', '988'], ['2026-03-01', -4000, 'CHECK', '989'], ['2026-03-02', -5000, 'CHECK', '990']]);

        $this->assertSame([
            $cashed->id => [[[$cashed->id], [], [$old->id], 'check_number', true]],
            $other->id => [],
            $unnumbered->id => [],
        ], $this->suggested());
    }

    public function test_a_group_is_suggested_only_when_one_alone_adds_up(): void
    {
        [$bank] = $this->bankLines([['2027-05-06', -10000]]);
        $lines = [$this->moneyLine('2027-05-01', -1000), $this->moneyLine('2027-05-04', -2000), $this->moneyLine('2027-05-05', -3000)];
        $this->moneyLine('2027-05-05', 4000);
        $this->assertSame([$bank->id => []], $this->suggested());

        $lines[] = $this->moneyLine('2027-05-13', -4000);
        $ids = array_column($lines, 'id');
        $this->assertSame([$bank->id => [[[$bank->id], $ids, [], 'group', true]]], $this->suggested());

        // Two groups are none, and one more line may make a second: 7,000 + 3,000, and 7,000 + 1,000 + 2,000.
        DB::beginTransaction();
        $this->moneyLine('2027-05-06', -7000);
        $this->assertSame([$bank->id => []], $this->suggested());
        DB::rollBack();

        // One line that agrees, and no group is looked for.
        $whole = $this->moneyLine('2027-05-06', -10000);
        $this->assertSame([$bank->id => [[[$bank->id], [$whole->id], [], 'amount', true]]], $this->suggested());
    }

    public function test_five_lines_are_a_group_only_as_one_days_payments(): void
    {
        [$bank, $two] = $this->bankLines([['2027-05-06', 1500, 'DEPOSIT'], ['2027-05-06', -1500, 'FEES']]);

        foreach ([100, 200, 300, 400, 500] as $amount) {
            $this->moneyLine('2027-05-04', $amount);
            $this->moneyLine('2027-05-04', -$amount);
        }

        $this->assertSame([$bank->id => [], $two->id => []], $this->suggested(), 'five entries are not payments');

        app(InvoicingSettings::class)->change(['start_date' => '2027-05-01']);
        $paid = [];

        foreach ([1100, 1200, 1300, 1400, 1501] as $amount) {
            $paid[] = $this->payment('2027-05-05', $amount);
        }

        [$whole] = $this->bankLines([['2027-05-07', 6501, 'DEPOSIT']]);
        $this->assertSame([[[$whole->id], array_column($paid, 'id'), [], 'day_payments', true]], $this->suggested()[$whole->id]);

        // Another day's payment is not in it.
        $this->payment('2027-05-06', 950);
        $this->assertSame([[[$whole->id], array_column($paid, 'id'), [], 'day_payments', true]], $this->suggested()[$whole->id]);
    }

    /** A customer's payment into checking, kept as credit. */
    private function payment(string $date, int $amount): LedgerLine
    {
        $payment = app(CustomerPayments::class)->record([
            'contact_id' => Contact::query()->where('is_customer', true)->orderBy('id')->firstOrFail()->id, 'payment_date' => $date, 'amount_minor' => $amount,
            'method' => 'check', 'reference' => '77', 'account_id' => $this->accountId('1010'), 'applications' => [], 'keep_credit' => true,
        ], md5("payment {$date} {$amount}"));

        return LedgerLine::query()->where('entry_id', $payment->entry_id)->where('account_id', $this->accountId('1010'))->sole();
    }

    public function test_two_bank_lines_to_one_line_in_the_books(): void
    {
        [$wages, $fee, $far] = $this->bankLines([['2027-05-06', -96885], ['2027-05-06', -4365], ['2027-05-20', -4365]]);
        $payroll = $this->moneyLine('2027-05-05', -101250);

        $answer = [[$wages->id, $fee->id], [$payroll->id], [], 'group', true];
        $this->assertSame([$wages->id => [$answer], $fee->id => [$answer], $far->id => []], $this->suggested());
        $this->assertSame([[
            'account_id' => $wages->account_id, 'bank_lines' => [['id' => $wages->id, 'attempt' => 0], ['id' => $fee->id, 'attempt' => 0]], 'ledger_lines' => [$payroll->id], 'start_items' => [],
        ]], app(BankSuggestions::class)->read($wages->account_id)->toConfirm(), 'listed once');

        // The fee has a line of its own too: two answers for it, and the group is no longer the only one.
        $own = $this->moneyLine('2027-05-06', -4365);
        $group = [[$wages->id, $fee->id], [$payroll->id], [], 'group', false];
        $this->assertSame([$wages->id => [$group], $fee->id => [[[$fee->id], [$own->id], [], 'amount', false], $group], $far->id => []], $this->suggested());
    }

    public function test_two_alike_and_two_alike_are_offered_both_to_both_too(): void
    {
        [$one, $two] = $this->bankLines([['2027-05-05', -750, 'PARKING'], ['2027-05-05', -750, 'PARKING']]);
        $first = $this->moneyLine('2027-05-04', -750);
        $second = $this->moneyLine('2027-05-04', -750);

        $both = [[$one->id, $two->id], [$first->id, $second->id], [], 'alike', false];
        $pair = static fn (BankLine $bank, LedgerLine $money): array => [[$bank->id], [$money->id], [], 'amount', false];
        $this->assertSame([
            $one->id => [$pair($one, $first), $pair($one, $second), $both],
            $two->id => [$pair($two, $first), $pair($two, $second), $both],
        ], $this->suggested());
        $this->assertSame([], app(BankSuggestions::class)->read($one->account_id)->toConfirm());

        // A third in the books, and which two is not known.
        $this->moneyLine('2027-05-04', -750);
        $this->assertSame([3, 3], array_map(count(...), array_values($this->suggested())));
        $this->assertNotContains('alike', array_column(array_merge(...array_values($this->suggested())), 3));
    }

    public function test_what_is_matched_taken_off_void_or_does_not_count(): void
    {
        [$bank, $other] = $this->bankLines([['2027-05-05', -2500], ['2027-05-05', -5000]]);
        $money = $this->moneyLine('2027-05-05', -2500);
        $match = $this->makeMatch($this->matchForm([$bank], [$money]));
        $this->assertSame([$other->id => []], $this->suggested(), 'neither side of a match');

        app(BankMatches::class)->takeOff($match);
        $this->assertSame([[[$bank->id], [$money->id], [], 'amount', true]], $this->suggested()[$bank->id]);
        $this->assertSame([1, 0], [$this->suggestedLine($bank)->attempt, $this->suggestedLine($other)->attempt]);
        $this->assertSame(1, app(BankSuggestions::class)->read($bank->account_id)->toConfirm()[0]['bank_lines'][0]['attempt']);

        // A document and its void sum to nothing: the one recorded in its place is the only answer.
        $wrong = $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-04', 'account_id' => $this->accountId('1010')]), 'wrong');
        $this->assertSame([[[$other->id], [$this->moneyOf($wrong)->id], [], 'amount', true]], $this->suggested()[$other->id]);
        $this->voidOf($wrong);
        $this->assertSame([], $this->suggested()[$other->id]);
        // The two may be matched to each other by hand, with a reason.
        $undone = LedgerLine::query()->whereHas('entry', static fn ($entry) => $entry->where('reverses_entry_id', $wrong->entry_id))->where('account_id', $this->accountId('1010'))->sole();
        $pair = $this->makeMatch(['reason' => 'Voided, never sent'] + $this->matchForm([], [$this->moneyOf($wrong), $undone]));
        $this->assertSame([], $this->suggested()[$other->id]);
        app(BankMatches::class)->takeOff($pair);
        $right = $this->check('2027-05-04', 5000, null);
        $this->assertSame([[[$other->id], [$right->id], [], 'amount', true]], $this->suggested()[$other->id]);

        // Once the document is matched, its void stands by itself (a payment the bank took back).
        $this->makeMatch($this->matchForm([$other], [$this->moneyOf($wrong)]));
        [$back] = $this->bankLines([['2027-05-10', 5000]]);
        $this->assertSame('amount', $this->suggested()[$back->id][0][3]);

        app(BankImports::class)->takeOff($back->bank_import_id, 'Wrong file');
        $this->assertSame([$bank->id], array_keys($this->suggested()));
        $this->assertSame([], $this->suggested('1020'), 'no bank start');

        // A later start leaves the line behind (R27).
        app(BankMatches::class)->takeOff((int) DB::table('bank_matches')->max('id'));
        app(BankStarts::class)->takeOff($this->start);
        $this->giveStart($this->startForm(['start_date' => '2027-05-05']), 'later');
        $this->assertSame([], $this->suggested());
    }

    public function test_more_than_ten_answers_and_too_many_lines_for_a_group(): void
    {
        [$bank, $sum] = $this->bankLines([['2027-05-05', -750], ['2027-05-05', -99900]]);

        for ($i = 0; $i < 12; $i++) {
            $this->moneyLine('2027-05-05', -750);
        }

        $line = $this->suggestedLine($bank);
        $this->assertSame([10, true, false], [count($line->answers), $line->more, $line->tooManyToTry]);
        $this->assertFalse($this->suggestedLine($sum)->tooManyToTry);

        for ($i = 0; $i < 19; $i++) {
            $this->moneyLine('2027-05-05', -(800 + $i));
        }

        $this->assertSame([[], true], [$this->suggestedLine($sum)->answers, $this->suggestedLine($sum)->tooManyToTry]);
    }

    public function test_reading_writes_nothing_and_locks_nothing(): void
    {
        $this->bankLines([['2027-05-05', -750]]);
        $this->moneyLine('2027-05-05', -750);
        $this->showLocksInQueries();
        $before = $this->digestOfTheBank();
        $locks = $this->locksOf(fn () => DB::transaction(fn () => $this->suggested()));
        $this->assertSame([[], $before], [$locks, $this->digestOfTheBank()]);
    }

    /**
     * 20,000 bank lines and 20,000 money lines, all unmatched, over about two years: the number of queries is that of a
     * small account, and none is asked for a line.
     */
    public function test_a_large_account_costs_the_same_few_queries(): void
    {
        $checking = $this->accountId('1010');
        $count = function () use ($checking): int {
            $queries = 0;
            $listening = true;
            DB::listen(static function () use (&$queries, &$listening): void {
                $queries += $listening ? 1 : 0;
            });
            app(BankSuggestions::class)->read($checking);
            $listening = false;

            return $queries;
        };
        [$small] = $this->bankLines([['2027-05-05', -750]]);
        $this->moneyLine('2027-05-05', -750);
        $few = $count();
        $this->assertLessThanOrEqual(5, $few);

        $entry = (int) DB::table('ledger_entries')->max('id');
        $lines = [];
        $bank = [];
        $entries = [];

        for ($i = 0; $i < 20000; $i++) {
            $date = Carbon::parse('2027-05-02')->addDays(intdiv($i, 28))->toDateString();
            $amount = -(1000 + ($i * 7919) % 900001);

            if ($i % 50 === 0) {
                $entries[] = ['id' => ++$entry, 'number' => "L-{$entry}", 'entry_date' => $date, 'kind' => 'journal', 'source_type' => 'large', 'source_id' => $entry, 'source_event' => 'posted', 'memo' => 'Large', 'posted_at' => '2027-05-10 12:00:00', 'posted_by' => 1, 'fingerprint' => str_repeat('b', 64)];
            }

            $lines[] = ['entry_id' => $entry, 'line_no' => $i % 50 + 1, 'account_id' => $checking, 'amount_minor' => $amount, 'entry_date' => $date];
            // Every tenth is a cent out, so it has no single line and a group is looked for.
            $bank[] = ['bank_import_id' => $small->bank_import_id, 'account_id' => $checking, 'line_date' => $date, 'amount_minor' => $amount - ($i % 10 === 0 ? 1 : 0), 'description' => 'LINE', 'identity' => hash('sha256', (string) $i), 'ordinal' => 1];
        }

        foreach (['ledger_entries' => $entries, 'ledger_lines' => $lines, 'bank_lines' => $bank] as $table => $rows) {
            foreach (array_chunk($rows, 500) as $some) {
                DB::table($table)->insert($some);
            }
        }

        $this->assertSame($few, $count());

        $started = hrtime(true);
        $read = app(BankSuggestions::class)->read($checking);
        $seconds = (hrtime(true) - $started) / 1e9;

        $this->assertCount(20001, $read->lines);
        $this->assertGreaterThan(15000, count($read->toConfirm()));
        $this->assertNotEmpty(array_filter($read->lines, static fn (SuggestedLine $line): bool => $line->tooManyToTry));
        $this->assertLessThan(30, $seconds);
    }
}
