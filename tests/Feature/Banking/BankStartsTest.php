<?php

namespace Tests\Feature\Banking;

use App\Banking\BankBalance;
use App\Banking\BankCheck;
use App\Banking\BankStarts;
use App\History\Action;
use App\History\History;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BankStart;
use App\Models\BankStartItem;
use App\Models\BankStartRemoval;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\GivesBankStarts;
use Tests\TestCase;

/**
 * Giving a bank start and taking it off (App\Banking\BankStarts), on small
 * books: what is written and that nothing posts; the check to the cent, with
 * the difference said, on a bank account and on a card; every refusal, each
 * changing nothing; old items; the same form twice; and taking a start off
 * and giving another.
 */
class BankStartsTest extends TestCase
{
    use GivesBankStarts;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
    }

    /** @return list<Refusal> */
    private function refusalsOf(array $form): array
    {
        $before = $this->digestOfTheBooks();

        try {
            $this->giveStart($form, 'refused');
        } catch (Refused $refused) {
            $this->assertSame($before, $this->digestOfTheBooks(), 'a refusal writes nothing');
            $this->assertEquals($refused->refusals(), app(BankStarts::class)->preview($form)['refusals'], 'the preview says the same');

            return $refused->refusals();
        }

        $this->fail('The start should have been refused.');
    }

    private function assertRefusedFor(array $reasons, array $form, ?string $sentence = null): void
    {
        $refusals = $this->refusalsOf($form);
        $this->assertSame($reasons, array_column($refusals, 'reason'));

        if ($sentence !== null) {
            $this->assertStringContainsString($sentence, $refusals[0]->sentence);
        }
    }

    public function test_a_start_is_written_with_its_items_and_a_history_line_and_posts_nothing(): void
    {
        $check = $this->moneyLine('2027-04-28', -85000);
        $entries = LedgerEntry::query()->count();
        $books = $this->booksOn('1010', '2027-04-30');

        $start = $this->giveStart($this->startForm(['outstanding' => [(string) $check->id, $check->id], 'old_items' => [
            ['date' => '2025-12-22', 'number' => ' 988 ', 'amount_minor' => '-4000'],
            ['date' => '', 'number' => null, 'amount_minor' => ''],
        ]]));

        $this->assertSame($entries, LedgerEntry::query()->count(), 'a start posts nothing');
        $this->assertSame(
            [$this->accountId('1010'), '2027-04-30', $books + 89000, $books, $check->entry_id, 1],
            [$start->account_id, $start->start_date, $start->bank_minor, $start->book_minor, $start->last_entry_id, $start->started_by],
        );
        $this->assertSame([
            [$check->id, null, null, -85000],
            [null, '2025-12-22', '988', -4000],
        ], $start->items->map(static fn (BankStartItem $item): array => [$item->ledger_line_id, $item->old_date, $item->old_number, $item->amount_minor])->all());

        $history = History::of(Action::SUBJECT_BANK_START, $start->id)->sole();
        $this->assertSame(Action::BANK_START_GIVEN, $history->action);
        $this->assertSame([
            'account_id' => $start->account_id, 'start_date' => '2027-04-30', 'bank_minor' => $books + 89000, 'book_minor' => $books,
            'last_entry_id' => $check->entry_id, 'outstanding_minor' => -89000, 'items' => 2,
        ], $history->new_values);
    }

    public function test_a_balance_that_does_not_agree_is_refused_with_the_difference_to_the_cent(): void
    {
        $check = $this->moneyLine('2027-04-28', -85000);
        $deposit = $this->moneyLine('2027-04-30', 30000);
        $sum = $this->booksOn('1010', '2027-04-30');
        $plain = static fn (int $minor): string => number_format($minor / 100, 2);

        $right = $this->startForm(['outstanding' => [$check->id]]);
        $this->assertRefusedFor(['start_does_not_agree'], ['bank_minor' => $right['bank_minor'] - 1] + $right,
            "The bank's balance is \$0.01 less than it comes to: {$plain($sum)} in the books and 850.00 outstanding make {$plain($sum + 85000)}. Look for");
        $this->assertRefusedFor(['start_does_not_agree'], ['bank_minor' => $right['bank_minor'] + 1] + $right, "The bank's balance is \$0.01 more than it comes to:");
        // The check left unticked: the difference is the check.
        $this->assertRefusedFor(['start_does_not_agree'], ['outstanding' => []] + $right, "is \$850.00 more than it comes to: {$plain($sum)} in the books and nothing outstanding.");
        // A deposit the bank had not shown is taken away.
        $this->assertRefusedFor(['start_does_not_agree'], $this->startForm(['outstanding' => [$deposit->id], 'bank_minor' => $sum]),
            "is \$300.00 more than it comes to: {$plain($sum)} in the books less 300.00 outstanding make {$plain($sum - 30000)}.");

        $sums = app(BankStarts::class)->preview(['bank_minor' => $right['bank_minor'] - 1] + $right)['sums'];
        $this->assertSame([$sum, -85000, $sum + 85000, $sum + 84999, -1, false], [$sums?->books, $sums?->outstanding, $sums?->comesTo(), $sums?->bank, $sums?->difference(), $sums?->agree()]);
        $this->assertSame([], app(BankStarts::class)->preview($right)['refusals']);
        $this->assertSame(0, BankStart::query()->count(), 'a preview writes nothing');
    }

    public function test_a_cards_balance_is_said_as_what_is_owed(): void
    {
        $this->assertSame([-12500, 12500, -2000], [BankBalance::stored(12500, true), BankBalance::stored(12500, false), BankBalance::stored(2000, true)]);
        $card = LedgerAccount::query()->where('code', '2010')->firstOrFail();
        $checking = LedgerAccount::query()->where('code', '1010')->firstOrFail();
        $this->assertSame(['$125.00 owed', '$20.00 owed to you', '$0.00 owed', "\u{2212}\$125.00"], [
            BankBalance::words($card, -12500), BankBalance::words($card, 2000), BankBalance::words($card, 0), BankBalance::words($checking, -12500),
        ]);

        $charge = $this->moneyLine('2027-04-29', -2500, '2010');
        $owed = -$this->booksOn('2010', '2027-04-30');
        $plain = static fn (int $minor): string => ($minor < 0 ? "\u{2212}" : '').number_format(abs($minor) / 100, 2);
        $right = $this->startForm(['outstanding' => [$charge->id]], '2010');
        $this->assertSame(-($owed - 2500), $right['bank_minor']);

        // One cent more owed is a cent less in the ledger's sign.
        $this->assertRefusedFor(['start_does_not_agree'], ['bank_minor' => $right['bank_minor'] - 1] + $right,
            "What the card is owed is \$0.01 more than it comes to: {$plain($owed)} owed in the books less 25.00 outstanding make {$plain($owed - 2500)}.");
        $this->assertSame($right['bank_minor'], $this->giveStart($right)->bank_minor);
    }

    public function test_what_an_account_a_date_and_a_balance_must_be(): void
    {
        $this->assertRefusedFor(['account_not_money'], $this->startForm(['account_id' => $this->accountId('1200')]));
        $this->assertRefusedFor(['account_not_money'], $this->startForm(['account_id' => 999999]));
        $this->assertRefusedFor(['account_not_money'], $this->startForm(['account_id' => null]));
        $old = app(ChartOfAccounts::class)->create(['code' => '1090', 'name' => 'Old checking', 'type' => 'asset', 'subtype' => 'bank']);
        app(ChartOfAccounts::class)->retire($old);
        $this->assertRefusedFor(['account_not_money'], $this->startForm(['account_id' => $old->id, 'bank_minor' => 0]));

        $form = $this->startForm();
        $this->assertRefusedFor(['date_invalid'], ['start_date' => '2027-02-30'] + $form);
        $this->assertRefusedFor(['date_invalid'], ['start_date' => null] + $form);
        $this->assertRefusedFor(['start_date_in_future'], $this->startForm(['start_date' => '2027-05-11']));
        $this->assertRefusedFor(['before_books_start'], $this->startForm(['start_date' => '2025-12-31']), 'The books start on January 1, 2026.');

        $this->assertRefusedFor(['amount_invalid'], ['bank_minor' => '12.50'] + $form);
        $this->assertRefusedFor(['amount_invalid'], ['bank_minor' => null] + $form);
        $this->assertRefusedFor(['amount_too_large'], ['bank_minor' => -100_000_000_000_000] + $form);

        // Every refusal at once, and no difference while something can't be read.
        $this->assertRefusedFor(['account_not_money', 'date_invalid', 'amount_invalid', 'old_item_date', 'zero_amount'], ['old_items' => [['date' => 'x', 'amount_minor' => 0]]]);

        // Today, the day the books start, and a day in closed books are all right: a start posts nothing.
        foreach (['2027-05-10', '2026-01-01', '2026-08-31'] as $index => $date) {
            $start = $this->giveStart($this->startForm(['start_date' => $date]), "day {$index}");
            $this->assertSame($date, $start->start_date);
            app(BankStarts::class)->takeOff($start);
        }
    }

    public function test_what_can_be_ticked_and_typed(): void
    {
        $later = $this->moneyLine('2027-05-01', -1000);
        $elsewhere = $this->moneyLine('2027-04-20', -1000, '1020');

        foreach (['later' => $later->id, 'another account\'s' => $elsewhere->id, 'none' => 999999, 'unreadable' => 'x', 'a list' => [1]] as $what => $id) {
            $form = $this->startForm();
            $refusals = $this->refusalsOf(['outstanding' => [$id]] + $form);
            $this->assertSame(['not_a_money_line'], array_column($refusals, 'reason'), $what);
        }

        $typed = fn (array $row): array => ['old_items' => [['date' => '', 'number' => '', 'amount_minor' => null], $row + ['date' => '2025-12-22', 'number' => '988', 'amount_minor' => -4000]]] + $this->startForm();
        $this->assertRefusedFor(['old_item_date'], $typed(['date' => '']));
        $this->assertRefusedFor(['old_item_date'], $typed(['date' => '2026-01-02']), 'The books start on January 1, 2026');
        $this->assertRefusedFor(['zero_amount'], $typed(['amount_minor' => 0]));
        $this->assertRefusedFor(['amount_invalid'], $typed(['amount_minor' => 'forty']));
        $this->assertRefusedFor(['amount_too_large'], $typed(['amount_minor' => 100_000_000_000_000]));
        $this->assertRefusedFor(['too_long'], $typed(['number' => str_repeat('9', 101)]));
        $this->assertSame(2, $this->refusalsOf($typed(['amount_minor' => 0]))[0]->line, 'the row as the form lists it');
        $this->assertRefusedFor(['too_many_start_items'], ['old_items' => array_fill(0, BankStarts::ITEMS_LIMIT + 1, ['date' => '2025-12-22', 'amount_minor' => -1])] + $this->startForm());

        // The day the books start is not after it.
        $this->assertCount(1, $this->giveStart($this->startForm(['old_items' => [['date' => '2026-01-01', 'number' => null, 'amount_minor' => 500]]]))->items);
    }

    public function test_an_account_has_one_start_and_the_same_form_answers_with_the_first(): void
    {
        $form = $this->startForm();
        $first = $this->giveStart($form);
        $after = $this->digestOfTheBooks();

        $again = $this->giveStart($form);
        $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated]);
        // The key decides, whatever the fields say.
        $this->assertSame($first->id, $this->giveStart(['bank_minor' => 1] + $form)->id);
        $this->assertSame($after, $this->digestOfTheBooks());

        $this->assertRefusedFor(['bank_start_stands'], $form, '1010 Checking has a bank start already, dated April 30, 2027.');

        // Another account has its own.
        $this->assertSame($first->id + 1, $this->giveStart($this->startForm([], '1020'), 'savings')->id);

        $this->expectException(InvalidArgumentException::class);
        app(BankStarts::class)->give($form, 'not a key');
    }

    public function test_the_chart_keeps_an_account_with_a_standing_start_a_bank_or_card_account_in_use(): void
    {
        $chart = app(ChartOfAccounts::class);
        $reserve = $chart->create(['code' => '1090', 'name' => 'Reserve', 'type' => 'asset', 'subtype' => 'bank']);
        $start = $this->giveStart($this->startForm([], '1090'), 'reserve');
        $before = $this->digestOfTheBooks();
        $account = (array) DB::table('ledger_accounts')->where('id', $reserve->id)->first();

        $refused = function (callable $act): array {
            try {
                $act();
            } catch (Refused $refused) {
                return [array_column($refused->refusals(), 'reason'), $refused->refusals()[0]->sentence];
            }

            $this->fail('The chart should have refused.');
        };

        $this->assertSame(
            [[Reasons::RETIRE_BANK_START_STANDS], '1090 Reserve has a bank start, dated April 30, 2027. Take the bank start off first, then retire it.'],
            $refused(fn () => $chart->retire($reserve->id)),
        );
        $this->assertSame(
            [[Reasons::KIND_BANK_START_STANDS], '1090 Reserve has a bank start, dated April 30, 2027, so it stays a bank or card account. Take the bank start off first.'],
            $refused(fn () => $chart->change($reserve->id, ['subtype' => 'other_current_asset'])),
        );
        $this->assertSame([Reasons::KIND_BANK_START_STANDS], $refused(fn () => $chart->change($reserve->id, ['type' => 'expense', 'subtype' => 'expense']))[0]);
        $this->assertSame($account, (array) DB::table('ledger_accounts')->where('id', $reserve->id)->first(), 'a refusal changes nothing');
        $this->assertSame($before, $this->digestOfTheBooks());

        // With a balance too, both are said.
        $this->giveStart($this->startForm(), 'checking');
        $this->assertSame([Reasons::RETIRE_BANK_START_STANDS, Reasons::RETIRE_WITH_BALANCE], $refused(fn () => $chart->retire($this->accountId('1010')))[0]);

        // Its name may change, and a bank account may become a card or a card a bank account: the start stands on either.
        $this->assertSame('Reserve fund', $chart->change($reserve->id, ['name' => 'Reserve fund'])->name);
        $this->assertSame('credit_card', $chart->change($reserve->id, ['type' => 'liability', 'subtype' => 'credit_card'])->subtype);
        $this->assertSame('bank', $chart->change($reserve->id, ['type' => 'asset', 'subtype' => 'bank'])->subtype);
        $this->assertSame([], array_column(app(BankCheck::class)->run(), 'code'));

        // The start taken off, both are done.
        app(BankStarts::class)->takeOff($start);
        $this->assertSame('other_current_asset', $chart->change($reserve->id, ['subtype' => 'other_current_asset'])->subtype);
        $this->assertTrue($chart->retire($reserve->id)->isRetired());
    }

    public function test_a_start_is_taken_off_once_and_another_given(): void
    {
        $check = $this->moneyLine('2027-04-28', -85000);
        $form = $this->startForm(['outstanding' => [$check->id]]);
        $first = $this->giveStart($form, 'first');
        $rows = (array) DB::table('bank_starts')->first();

        $removal = app(BankStarts::class)->takeOff($first, ' The wrong month ');
        $this->assertSame(['The wrong month', 1], [$removal->reason, $removal->removed_by]);
        $this->assertSame([Action::BANK_START_TAKEN_OFF, Action::BANK_START_GIVEN], History::of(Action::SUBJECT_BANK_START, $first->id)->pluck('action')->all());

        // Again: the first answer stands, reason and all.
        $after = $this->digestOfTheBooks();
        $this->assertSame([$removal->id, 'The wrong month'], [app(BankStarts::class)->takeOff($first->id, 'Another')->id, BankStartRemoval::query()->sole()->reason]);
        $this->assertSame($after, $this->digestOfTheBooks());
        $this->assertSame($rows, (array) DB::table('bank_starts')->first(), 'the start itself never changes');

        // The first form's key still answers with the start it gave, now off; a new form gives a new one with the same line ticked.
        $this->assertNotNull($this->giveStart($form, 'first')->removal);
        $second = $this->giveStart($form, 'second');
        $this->assertSame([$first->id + 1, $check->id], [$second->id, $second->items->sole()->ledger_line_id]);
        $this->assertNull($second->removal);
    }

    public function test_a_start_stays_while_a_match_or_a_statement_of_its_account_stands(): void
    {
        $start = $this->giveStart($this->startForm());
        $card = $this->giveStart($this->startForm([], '2010'), 'card');
        $at = '2027-05-10 12:00:00';
        // Matching and statements are later steps, so their rows are written here as section M shapes them.
        $match = DB::table('bank_matches')->insertGetId(['account_id' => $start->account_id, 'made' => 'matched', 'request_key' => md5('match'), 'matched_at' => $at]);
        $statement = DB::table('reconciliations')->insertGetId([
            'account_id' => $start->account_id, 'end_date' => '2027-05-09', 'closing_minor' => 0, 'book_minor' => 0, 'outstanding_minor' => 0, 'straddling_minor' => 0, 'bank_line_count' => 0,
            'outstanding_count' => 0, 'straddling_count' => 0, 'last_entry_id' => 1, 'last_match_id' => $match, 'request_key' => md5('statement'), 'finished_at' => $at,
        ]);

        $refused = function (array $reasons, ?string $reason = null) use ($start): void {
            $before = $this->digestOfTheBooks();

            try {
                app(BankStarts::class)->takeOff($start, $reason);
                $this->fail('The start should have stayed.');
            } catch (Refused $refusal) {
                $this->assertSame($reasons, $refusal->reasons());
            }

            $this->assertSame($before, $this->digestOfTheBooks());
        };

        $refused(['bank_start_has_match', 'bank_start_reconciled', 'too_long'], str_repeat('x', 201));
        DB::table('bank_match_removals')->insert(['bank_match_id' => $match, 'removed_at' => $at]);
        $refused(['bank_start_reconciled']);
        // Another account's are nothing to it.
        $this->assertNotNull(app(BankStarts::class)->takeOff($card)->id);
        DB::table('reconciliation_undos')->insert(['reconciliation_id' => $statement, 'reason' => 'A wrong match', 'undone_at' => $at]);
        $this->assertNull(app(BankStarts::class)->takeOff($start)->reason);
    }

    public function test_books_with_no_entry_can_have_a_start(): void
    {
        $this->migrateFreshOnTheSelectedEngine();
        $this->signInTheInvoicingOwner();
        $account = app(ChartOfAccounts::class)->create(['code' => '1010', 'name' => 'Checking', 'type' => 'asset', 'subtype' => 'bank']);
        $form = ['account_id' => $account->id, 'start_date' => '2027-04-30', 'bank_minor' => 0];

        $this->assertRefusedFor(['old_item_date'], ['old_items' => [['date' => '2027-05-01', 'amount_minor' => -100]]] + $form, 'on or before the start date, April 30, 2027');
        $this->assertSame(0, $this->giveStart($form)->last_entry_id);
    }
}
