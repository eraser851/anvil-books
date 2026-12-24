<?php

namespace Tests\Feature\Banking;

use App\Banking\BankImports;
use App\Banking\BankMatches;
use App\Banking\BankRecordings;
use App\Banking\BankStarts;
use App\Banking\ConfirmedMatch;
use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Invoicing\CustomerPayments;
use App\Invoicing\InvoicingSettings;
use App\Ledger\ChartOfAccounts;
use App\Models\BankMatch;
use App\Models\BankMatchLine;
use App\Models\BankMatchRemoval;
use App\Models\BankStart;
use App\Models\HistoryEntry;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MatchesBankLines;
use Tests\TestCase;

/**
 * Matching bank lines with what is in the books (App\Banking\BankMatches):
 * every shape of a match, taking one off and matching again, a list confirmed
 * together, and every refusal, each of which changes nothing. The books are
 * those of RecordsExpenses on May 10, 2027, with checking started on April 30.
 */
class BankMatchesTest extends TestCase
{
    use MatchesBankLines;
    use RunsOnEngines;

    private BankStart $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $check = $this->moneyLine('2027-04-28', -85000);
        $this->start = $this->giveStart($this->startForm(['outstanding' => [$check->id], 'old_items' => [['date' => '2025-12-22', 'number' => '988', 'amount_minor' => -4000]]]));
    }

    /** @return list<array{int|null, int|null, int|null, int}> a match's lines: bank line, money line, start item, amount */
    private function rowsOf(BankMatch $match): array
    {
        return $match->lines()->get()->map(static fn (BankMatchLine $line): array => [$line->bank_line_id, $line->ledger_line_id, $line->start_item_id, $line->amount_minor])->all();
    }

    private function assertTheCheckPasses(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_one_to_one_writes_the_match_and_posts_nothing(): void
    {
        [$bank] = $this->bankLines([['2027-05-05', -2500]]);
        $money = $this->moneyLine('2027-05-03', -2500);
        $entries = LedgerEntry::query()->count();

        $match = $this->makeMatch($this->matchForm([$bank], [$money]), 'one');

        $this->assertSame([$bank->account_id, 'matched', null, null, null, null, md5('one'), auth()->id()], [
            $match->account_id, $match->made, $match->rule_id, $match->document_type, $match->document_id, $match->reason, $match->request_key, $match->matched_by,
        ]);
        $this->assertSame([[$bank->id, null, null, -2500], [null, $money->id, null, -2500]], $this->rowsOf($match));
        $this->assertSame($entries, LedgerEntry::query()->count(), 'a match posts nothing');

        $line = HistoryEntry::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(['bank_match.made', 'bank_match', $match->id], [$line->action, $line->subject_type, $line->subject_id]);
        $this->assertEquals(['account_id' => $bank->account_id, 'made' => 'matched', 'amount_minor' => -2500, 'reason' => null, 'bank_lines' => [$bank->id], 'ledger_lines' => [$money->id], 'start_items' => []], $line->new_values);
        $this->assertTheCheckPasses();
    }

    public function test_one_to_several_several_to_one_and_several_to_several(): void
    {
        [$deposit, $wages, $fee, $one, $two] = $this->bankLines([['2027-05-05', 49500], ['2027-05-06', -96885], ['2027-05-06', -4365], ['2027-05-07', -750], ['2027-05-07', -900]]);
        $payments = [$this->moneyLine('2027-05-04', 33000), $this->moneyLine('2027-05-04', 16500)];
        $payroll = $this->moneyLine('2027-05-05', -101250);
        $two2 = [$this->moneyLine('2027-05-07', -1000), $this->moneyLine('2027-05-07', -650)];

        $this->assertCount(3, $this->rowsOf($this->makeMatch($this->matchForm([$deposit], $payments))));
        $this->assertCount(3, $this->rowsOf($this->makeMatch($this->matchForm([$wages, $fee], [$payroll]))));
        $this->assertCount(4, $this->rowsOf($this->makeMatch($this->matchForm([$one, $two], $two2))));
        $this->assertTheCheckPasses();
    }

    public function test_bank_lines_alone_that_sum_to_zero(): void
    {
        [$error, $correction, $other] = $this->bankLines([['2027-05-05', -2500, 'WRONG'], ['2027-05-06', 2500, 'CORRECTED'], ['2027-05-06', 2499, 'OTHER']]);

        $this->assertChangesNothing(['sides_not_equal'], fn () => $this->makeMatch($this->matchForm([$error, $other])), "the bank's lines add up to \u{2212}\$0.01. Choose what they are in the books.");
        $this->assertChangesNothing(['sides_not_equal'], fn () => $this->makeMatch($this->matchForm([$error])));
        $this->assertSame([[$error->id, null, null, -2500], [$correction->id, null, null, 2500]], $this->rowsOf($this->makeMatch($this->matchForm([$error, $correction]))));
        $this->assertTheCheckPasses();
    }

    public function test_lines_in_the_books_alone_that_sum_to_zero_with_a_reason(): void
    {
        $wrong = $this->moneyLine('2027-05-05', -2500);
        $right = $this->moneyLine('2027-05-06', 2500);
        $short = $this->moneyLine('2027-05-06', 2499);
        $form = $this->matchForm([], [$wrong, $right]);
        $other = $this->moneyLine('2027-05-06', -2500);
        $entries = LedgerEntry::query()->count();

        // The fixture's shapes: without a reason; leaving something, with one and without.
        foreach ([[], ['reason' => null], ['reason' => "  \n "], ['reason' => ['x']]] as $none) {
            $this->assertChangesNothing(['group_without_a_reason'], fn () => $this->makeMatch($none + $form), 'Say why these lines in the books are matched to each other');
        }
        $this->assertChangesNothing(['sides_not_equal'], fn () => $this->makeMatch(['reason' => 'Entered twice.'] + $this->matchForm([], [$wrong, $short])), "the lines in the books add up to \u{2212}\$0.01.");
        $this->assertChangesNothing(['sides_not_equal', 'group_without_a_reason'], fn () => $this->makeMatch($this->matchForm([], [$wrong, $short])));
        $this->assertChangesNothing(['too_long'], fn () => $this->makeMatch(['reason' => str_repeat('x', 201)] + $form));
        // One line named twice is one line.
        $this->assertChangesNothing(['match_needs_lines'], fn () => $this->makeMatch(['ledger_lines' => [$wrong->id, $wrong->id], 'reason' => 'Entered twice.'] + $form));

        $match = $this->makeMatch(['reason' => ' Entered twice. '] + $form, 'alone');
        $this->assertSame(['matched', 'Entered twice.'], [$match->made, $match->reason]);
        $this->assertSame([[null, $wrong->id, null, -2500], [null, $right->id, null, 2500]], $this->rowsOf($match));
        $this->assertSame($entries, LedgerEntry::query()->count(), 'a match posts nothing');
        $this->assertEquals(['account_id' => $match->account_id, 'made' => 'matched', 'amount_minor' => 0, 'reason' => 'Entered twice.', 'bank_lines' => [], 'ledger_lines' => [$wrong->id, $right->id], 'start_items' => []], HistoryEntry::query()->orderByDesc('id')->firstOrFail()->new_values);
        $this->assertSame($match->id, $this->makeMatch($form, 'alone')->id, 'the same form');

        // Each line is held, against the bank and against another group.
        [$bank] = $this->bankLines([['2027-05-06', -2500]]);
        $this->assertChangesNothing(['money_line_matched'], fn () => $this->makeMatch($this->matchForm([$bank], [$wrong])));
        $this->assertChangesNothing(['money_line_matched'], fn () => $this->makeMatch(['reason' => 'Again'] + $this->matchForm([], [$right, $other])));
        $this->assertTheCheckPasses();

        // With a bank line there is no reason to keep.
        app(BankMatches::class)->takeOff($match);
        $this->assertNull($this->makeMatch(['reason' => 'Not asked'] + $this->matchForm([$bank], [$wrong]))->reason);
        $this->assertTheCheckPasses();
    }

    public function test_the_other_rules_hold_for_lines_in_the_books_alone(): void
    {
        [$check, $old] = $this->start->items->all();
        $back = $this->moneyLine('2027-05-05', 85000);
        $settled = $this->moneyLineSettled();
        $elsewhere = $this->moneyLine('2027-05-05', -85000, '1020');
        $why = ['reason' => 'Voided, never sent'];

        $this->assertChangesNothing(['another_account'], fn () => $this->makeMatch($why + $this->matchForm([], [$back, $elsewhere])));
        $this->assertChangesNothing(['money_line_settled'], fn () => $this->makeMatch(['ledger_lines' => [$settled, $back->id]] + $why + $this->matchForm([])));
        $this->assertChangesNothing(['start_item_by_its_line'], fn () => $this->makeMatch(['ledger_lines' => [$check->ledger_line_id, $back->id]] + $why + $this->matchForm([])));

        // By its item: a check outstanding at the start, and what was entered to undo it.
        $match = $this->makeMatch($why + $this->matchForm([], [$check, $back]));
        $this->assertSame([[null, $back->id, null, 85000], [null, null, $check->id, -85000]], $this->rowsOf($match));
        $this->makeMatch($why + $this->matchForm([], [$old, $this->moneyLine('2027-05-05', 4000)]));
        $this->assertChangesNothing(['bank_start_has_match'], fn () => app(BankStarts::class)->takeOff($this->start));
        $this->assertTheCheckPasses();
    }

    private function moneyLineSettled(): int
    {
        return (int) DB::table('ledger_lines')->where('account_id', $this->accountId('1010'))->where('id', '<', $this->start->items->firstOrFail()->ledger_line_id)->orderByDesc('id')->value('id');
    }

    /** R13a: such a group is locked with a statement that ends on or after all its lines, and was finished after the group was made. */
    public function test_lines_in_the_books_alone_are_locked_with_the_statement_that_left_them_out(): void
    {
        $group = fn (string $last): BankMatch => $this->makeMatch(['reason' => 'Entered twice.'] + $this->matchForm([], [$this->moneyLine('2027-05-03', -1000), $this->moneyLine($last, 1000)]));
        $service = app(BankMatches::class);

        // Its last line on the end date, and it is the last match the statement knew.
        $locked = $group('2027-05-05');
        $this->statementRow('1010', '2027-05-05', undone: true, lastMatch: $locked->id);
        $this->statementRow('1020', '2027-05-05', lastMatch: $locked->id);
        $statement = $this->statementRow('1010', '2027-05-05', lastMatch: $locked->id);
        $this->assertChangesNothing(['match_reconciled'], fn () => $service->takeOff($locked), 'This match is on the statement reconciled through May 5, 2027. Undo that statement first.');

        // One line after the end date, and one made later: the statement still lists their lines, so neither is locked.
        $after = $group('2027-05-05');
        $this->assertNotNull($service->takeOff($after)->id);
        $across = $group('2027-05-06');
        $this->statementRow('1010', '2027-05-05', lastMatch: $across->id);
        $this->assertNotNull($service->takeOff($across)->id);

        // Statements taken back, it comes off; so it does when only an undone one or another account's has it.
        foreach (DB::table('reconciliations')->where('account_id', $this->accountId('1010'))->where('id', '>=', $statement)->pluck('id') as $id) {
            DB::table('reconciliation_undos')->insert(['reconciliation_id' => $id, 'undone_at' => now(), 'undone_by' => 1, 'reason' => 'Wrong']);
        }
        $this->assertNotNull($service->takeOff($locked)->id);

        // An outstanding item goes by its own date, before the start.
        $item = $this->makeMatch(['reason' => 'Never cashed'] + $this->matchForm([], [$this->start->items->last(), $this->moneyLine('2027-05-07', 4000)]));
        $this->statementRow('1010', '2027-05-06', lastMatch: $item->id);
        $this->assertNotNull($service->takeOff($item)->id);
    }

    public function test_items_of_the_bank_start_are_matched_as_items(): void
    {
        [$cashed, $old] = $this->bankLines([['2027-05-05', -85000], ['2027-05-06', -4000]]);
        [$check, $before] = $this->start->items->all();

        $this->assertSame([[$cashed->id, null, null, -85000], [null, null, $check->id, -85000]], $this->rowsOf($this->makeMatch($this->matchForm([$cashed], [$check]))));
        $this->assertSame([[$old->id, null, null, -4000], [null, null, $before->id, -4000]], $this->rowsOf($this->makeMatch($this->matchForm([$old], [$before]))));
        $this->assertChangesNothing(['bank_line_matched', 'money_line_matched'], fn () => $this->makeMatch($this->matchForm([$cashed], [$check])), 'The outstanding item of April 28, 2027 for');
        $this->assertTheCheckPasses();
    }

    public function test_a_card_and_an_entry_posted_late(): void
    {
        $this->giveStart($this->startForm([], '2010'), 'card');
        [$charge] = $this->bankLines([['2027-05-05', -6420]], '2010');
        $late = $this->moneyLine('2027-04-15', -6420, '2010');

        // Dated before the start and posted after it, so the start did not settle it.
        $this->assertCount(2, $this->rowsOf($this->makeMatch($this->matchForm([$charge], [$late], '2010'))));
        $this->assertTheCheckPasses();
    }

    public function test_the_same_form_twice_is_one_match_and_it_stays_the_answer_once_taken_off(): void
    {
        [$bank] = $this->bankLines([['2027-05-05', -2500]]);
        $form = $this->matchForm([$bank], [$this->moneyLine('2027-05-03', -2500)]);
        $match = $this->makeMatch($form, 'twice');
        $before = $this->digestOfTheBank();

        $again = $this->makeMatch($form, 'twice');
        $this->assertSame([$match->id, false], [$again->id, $again->wasRecentlyCreated]);
        // The key alone answers, whatever is sent with it.
        $this->assertSame($match->id, $this->makeMatch([], 'twice')->id);
        $this->assertSame($before, $this->digestOfTheBank());

        app(BankMatches::class)->takeOff($match);
        $this->assertSame($match->id, $this->makeMatch($form, 'twice')->id);
        $this->assertSame(1, BankMatch::query()->count());
    }

    public function test_a_key_that_is_not_one_is_a_fault_of_the_page(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(BankMatches::class)->make([], 'not a key');
    }

    public function test_taking_off_and_matching_again_with_the_line_counted_each_time(): void
    {
        [$bank] = $this->bankLines([['2027-05-05', -2500]]);
        $money = $this->moneyLine('2027-05-03', -2500);
        $opened = $this->matchForm([$bank], [$money]);
        $match = $this->makeMatch($opened);

        $removal = app(BankMatches::class)->takeOff($match);
        $this->assertSame([$match->id, null, auth()->id()], [$removal->bank_match_id, $removal->reason, $removal->removed_by]);
        $history = HistoryEntry::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(['bank_match.taken_off', $match->id], [$history->action, $history->subject_id]);
        $this->assertEquals(['account_id' => $bank->account_id, 'made' => 'matched', 'reason' => null], $history->new_values);
        $this->assertCount(2, $this->rowsOf($match), 'its rows stay');

        // Twice is once (R11).
        $before = $this->digestOfTheBank();
        $this->assertSame($removal->id, app(BankMatches::class)->takeOff($match->id, 'Another reason')->id);
        $this->assertSame($before, $this->digestOfTheBank());

        // A form opened before is of an earlier attempt, on a new key too; one from a later attempt is no better.
        $says = "The bank's line of May 5, 2027 for \u{2212}\$25.00 has changed since you opened the form";
        $this->assertChangesNothing(['line_changed'], fn () => $this->makeMatch($opened), $says);
        foreach ([2, -1, null, 'x'] as $attempt) {
            $this->assertChangesNothing(['line_changed'], fn () => $this->makeMatch(['bank_lines' => [['id' => $bank->id, 'attempt' => $attempt]]] + $opened), $says);
        }
        $this->assertChangesNothing(['line_changed'], fn () => $this->makeMatch(['bank_lines' => [['id' => $bank->id, 'attempt' => 1], ['id' => $bank->id, 'attempt' => 0]]] + $opened));

        $form = $this->matchForm([$bank], [$money]);
        $this->assertSame(1, $form['bank_lines'][0]['attempt']);
        $second = $this->makeMatch($form);
        $this->assertChangesNothing(['bank_line_matched', 'money_line_matched'], fn () => $this->makeMatch($form));
        $this->assertChangesNothing(['line_changed', 'money_line_matched'], fn () => $this->makeMatch($opened));
        app(BankMatches::class)->takeOff($second);
        $this->assertSame(2, $this->matchForm([$bank])['bank_lines'][0]['attempt']);
        $this->assertTheCheckPasses();
    }

    public function test_a_reason_is_asked_only_when_the_match_made_a_document(): void
    {
        app(InvoicingSettings::class)->change(['start_date' => '2027-02-01']);
        [$one, $two, $three] = $this->bankLines([['2027-05-05', -2500], ['2027-05-06', -2600], ['2027-05-07', -2700]]);
        $service = app(BankMatches::class);
        $plain = $this->makeMatch($this->matchForm([$one], [$this->moneyLine('2027-05-03', -2500)]));

        $this->assertChangesNothing(['too_long'], fn () => $service->takeOff($plain, str_repeat('x', 201)));
        $this->assertSame(str_repeat('x', 200), $service->takeOff($plain, ' '.str_repeat('x', 200).' ')->reason);

        $payment = app(CustomerPayments::class)->record([
            'contact_id' => $this->customerOnly()->id, 'payment_date' => '2027-05-03', 'amount_minor' => 2700, 'method' => 'check', 'account_id' => $three->account_id, 'applications' => [], 'keep_credit' => true,
        ], md5('payment'));
        $made = [
            'recorded' => app(BankRecordings::class)->record($two, RecordAs::Expense, ['method' => 'other', 'lines' => [['account_id' => $this->accountId('6040'), 'amount_minor' => 2600]]], 0)->id,
            'returned' => app(ReturnedPayments::class)->record($three, $payment, 0)->id,
        ];

        foreach ($made as $how => $id) {
            $this->assertSame($how, BankMatch::query()->findOrFail($id)->made);
            $this->assertChangesNothing(['reason_required'], fn () => $service->takeOff($id, '  '), 'Say why the match is taken off');
            $this->assertSame('A wrong account', $service->takeOff($id, 'A wrong account')->reason);
        }

        $this->assertTheCheckPasses();
    }

    public function test_a_match_on_a_finished_statement_stays(): void
    {
        [$bank, $later] = $this->bankLines([['2027-05-05', -2500], ['2027-05-08', -2600]]);
        $match = $this->makeMatch($this->matchForm([$bank], [$this->moneyLine('2027-05-03', -2500)]));
        // Its money line is dated inside the statement and its bank line after it: check 1207's case.
        $straddles = $this->makeMatch($this->matchForm([$later], [$this->moneyLine('2027-05-04', -2600)]));
        $this->statementRow('1010', '2027-05-04');
        $this->statementRow('1010', '2027-05-09', undone: true);

        $this->assertNotNull(app(BankMatches::class)->takeOff($straddles)->id);
        $this->statementRow('1010', '2027-05-05');
        $this->assertChangesNothing(['match_reconciled'], fn () => app(BankMatches::class)->takeOff($match), 'This match is on the statement reconciled through May 5, 2027. Undo that statement first.');
    }

    public function test_the_refusals_of_a_match(): void
    {
        [$bank, $other] = $this->bankLines([['2027-05-05', -2500], ['2027-05-06', -2500]]);
        $money = $this->moneyLine('2027-05-03', -2500);
        $savings = $this->giveStart($this->startForm(['old_items' => [['date' => '2025-12-20', 'amount_minor' => -2500]]], '1020'), 'savings');
        [$onSavings] = $this->bankLines([['2027-05-05', -2500]], '1020');
        $moneyOnSavings = $this->moneyLine('2027-05-03', -2500, '1020');
        $settled = $this->moneyLine('2027-05-03', -2500, '2010');
        $refused = fn (array $reasons, array $form, string $says = '') => $this->assertChangesNothing($reasons, fn () => $this->makeMatch($form), $says);
        $good = $this->matchForm([$bank], [$money]);

        // The account.
        $refused(['account_not_money'], ['account_id' => null] + $good);
        $refused(['account_not_money'], ['account_id' => $this->accountId('6030')] + $good);
        $refused(['no_bank_start'], $this->matchForm([$bank], [$settled], '2010'), 'has no bank start yet, so it has nothing to match');

        // Nothing at all, and one line in the books alone.
        $refused(['match_needs_lines'], $this->matchForm([]));
        $refused(['match_needs_lines'], ['reason' => 'Why not'] + $this->matchForm([], [$money]), 'or two or more lines in the books that add up to $0.00');

        // A cent.
        $refused(['sides_not_equal'], $this->matchForm([$bank], [$this->moneyLine('2027-05-03', -2499)]), "The bank's side adds up to \u{2212}\$25.00 and the books' to \u{2212}\$24.99, a difference of \$0.01.");
        $refused(['sides_not_equal'], $this->matchForm([$bank, $other], [$money]));

        // Two accounts, whichever side is the stranger.
        $refused(['another_account'], $this->matchForm([$bank], [$moneyOnSavings]), 'is not on 1010 Checking. Both sides of a match are on one account.');
        $refused(['another_account'], $this->matchForm([$onSavings], [$money]));
        $refused(['another_account'], $this->matchForm([$bank], [$savings->items->first()]));
        $refused(['another_account', 'another_account'], $this->matchForm([$onSavings], [$moneyOnSavings]));

        // What is not there.
        $refused(['bank_line_not_counted'], ['bank_lines' => [['id' => 999999, 'attempt' => 0]]] + $good, 'is not in the books');
        $refused(['bank_line_not_counted'], ['bank_lines' => ['nonsense']] + $good);
        $refused(['not_a_money_line'], ['ledger_lines' => [999999]] + $good);
        $refused(['not_a_money_line'], ['ledger_lines' => ['x']] + $good);
        $refused(['not_a_money_line'], ['ledger_lines' => [], 'start_items' => [999999]] + $good);

        // Every reason at once, and the sums only when nothing else is wrong.
        $refused(['bank_line_not_counted', 'another_account'], ['bank_lines' => [['id' => 999999, 'attempt' => 0]], 'ledger_lines' => [$moneyOnSavings->id]] + $good);

        // The books' other lines of an entry are lines of other accounts.
        $refused(['another_account'], ['ledger_lines' => [$money->id + 1]] + $good);

        $rows = array_map(static fn (int $id): array => ['id' => $id, 'attempt' => 0], range(1, 500));
        $refused(['too_many_match_lines'], ['bank_lines' => $rows] + $good, 'at most 500 lines');

        // Named twice is named once.
        $match = $this->makeMatch(['bank_lines' => [$good['bank_lines'][0], $good['bank_lines'][0]], 'ledger_lines' => [$money->id, (string) $money->id]] + $good);
        $this->assertCount(2, $this->rowsOf($match));

        // A line held already, on either side.
        $refused(['bank_line_matched'], $this->matchForm([$bank], [$this->moneyLine('2027-05-03', -2500)]), "The bank's line of May 5, 2027 for \u{2212}\$25.00 is matched already.");
        $refused(['money_line_matched'], $this->matchForm([$other], [$money]), $money->entry->number.' of May 3, 2027 is matched already.');
        $this->assertTheCheckPasses();
    }

    public function test_settled_lines_and_items_by_their_ledger_line_are_refused(): void
    {
        [$bank] = $this->bankLines([['2027-05-05', -85000]]);
        $item = $this->start->items->firstOrFail();
        $settled = $this->moneyLineSettled();
        $form = $this->matchForm([$bank]);

        $this->assertChangesNothing(['money_line_settled'], fn () => $this->makeMatch(['ledger_lines' => [$settled]] + $form), 'was already at the bank when the bank start of April 30, 2027 was given');
        $this->assertChangesNothing(['start_item_by_its_line'], fn () => $this->makeMatch(['ledger_lines' => [$item->ledger_line_id]] + $form), "Choose it from the start's outstanding items.");
        // One check is never matched under two names.
        $this->makeMatch($this->matchForm([$bank], [$item]));
        $this->assertChangesNothing(['bank_line_matched', 'start_item_by_its_line'], fn () => $this->makeMatch(['ledger_lines' => [$item->ledger_line_id]] + $form));
    }

    public function test_bank_lines_that_do_not_count_are_not_matched(): void
    {
        [$gone] = $this->bankLines([['2027-05-05', -2500]]);
        [$behind] = $this->bankLines([['2027-05-02', -2600]]);
        $money = $this->moneyLine('2027-05-08', -2500);
        $late = $this->moneyLine('2027-05-08', -2600);
        app(BankImports::class)->takeOff($gone->bank_import_id, 'The wrong file');
        $this->assertChangesNothing(['bank_line_not_counted'], fn () => $this->makeMatch($this->matchForm([$gone], [$money])), 'its import was taken off, or it is dated on or before the bank start');

        // A later start leaves the line of May 2 behind (R27), and its own items take the place of the first start's.
        $item = $this->start->items->last();
        app(BankStarts::class)->takeOff($this->start);
        $this->giveStart($this->startForm(['start_date' => '2027-05-04']), 'later');
        $this->assertChangesNothing(['bank_line_not_counted'], fn () => $this->makeMatch($this->matchForm([$behind], [$late])));
        [$bank] = $this->bankLines([['2027-05-06', -4000]]);
        $this->assertChangesNothing(['not_a_money_line'], fn () => $this->makeMatch($this->matchForm([$bank], [$item])), 'is from a bank start that was taken off');
        $this->assertSame([], app(BankMatches::class)->confirm([]));
    }

    public function test_an_import_and_a_start_stay_while_a_real_match_stands(): void
    {
        [$bank, $other] = $this->bankLines([['2027-05-05', -2500], ['2027-05-06', -100]]);
        $match = $this->makeMatch($this->matchForm([$bank], [$this->moneyLine('2027-05-03', -2500)]));

        $this->assertChangesNothing(['import_has_a_match'], fn () => app(BankImports::class)->takeOff($bank->bank_import_id, 'Wrong'), "1 of the import's 2 lines are matched.");
        $this->assertChangesNothing(['bank_start_has_match'], fn () => app(BankStarts::class)->takeOff($this->start));
        $second = $this->makeMatch($this->matchForm([$other], [$this->moneyLine('2027-05-06', -100)]));
        $this->assertChangesNothing(['import_has_a_match'], fn () => app(BankImports::class)->takeOff($bank->bank_import_id, 'Wrong'), "2 of the import's 2 lines are matched.");

        app(BankMatches::class)->takeOff($match);
        app(BankMatches::class)->takeOff($second);
        $this->assertNotNull(app(BankImports::class)->takeOff($bank->bank_import_id, 'Wrong')->id);
        $this->assertNotNull(app(BankStarts::class)->takeOff($this->start)->id);
        $this->assertTheCheckPasses();
    }

    public function test_a_list_is_confirmed_one_by_one_and_says_which_was_refused(): void
    {
        [$a, $b, $c] = $this->bankLines([['2027-05-05', -2500], ['2027-05-06', -2600], ['2027-05-07', -2700]]);
        $money = array_map(fn (int $amount) => $this->moneyLine('2027-05-05', $amount), [-2500, -2600, -2700]);
        $forms = [
            'a' => ['fields' => $this->matchForm([$a], [$money[0]]), 'request_key' => md5('a')],
            'b' => ['fields' => $this->matchForm([$b], [$money[0]]), 'request_key' => md5('b')],
            'c' => ['fields' => $this->matchForm([$c], [$money[2]]), 'request_key' => md5('c')],
        ];
        $levels = [];
        DB::listen(static function ($query) use (&$levels): void {
            if (str_contains($query->sql, 'insert into "bank_matches"') || str_contains($query->sql, 'insert into `bank_matches`')) {
                $levels[] = $query->connection->transactionLevel();
            }
        });

        $told = static fn (array $answers): array => array_map(static fn (ConfirmedMatch $one): int|array => $one->match->id ?? $one->refused?->reasons() ?? [], $answers);
        $first = $told(app(BankMatches::class)->confirm($forms));
        $this->assertSame(['a' => 1, 'b' => ['money_line_matched'], 'c' => 2], $first);
        $this->assertSame([1, 1], $levels, 'each in a transaction of its own');
        $before = $this->digestOfTheBank();
        $this->assertSame($first, $told(app(BankMatches::class)->confirm($forms)), 'the same list again answers the same');
        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertTheCheckPasses();
    }

    public function test_a_match_joins_the_callers_transaction(): void
    {
        [$bank] = $this->bankLines([['2027-05-05', -2500]]);
        $before = $this->digestOfTheBank();

        try {
            DB::transaction(function () use ($bank): void {
                $money = $this->moneyLine('2027-05-05', -2500);
                $this->makeMatch($this->matchForm([$bank], [$money]));

                throw new RuntimeException('The page changed its mind.');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertSame([0, 0, 0], [BankMatch::query()->count(), BankMatchLine::query()->count(), BankMatchRemoval::query()->count()]);
    }

    public function test_a_retired_account_cannot_be_matched_because_its_start_keeps_it_in_use(): void
    {
        $account = app(ChartOfAccounts::class)->create(['code' => '1015', 'name' => 'Cash box', 'type' => 'asset', 'subtype' => 'bank']);
        app(ChartOfAccounts::class)->retire($account);
        $this->assertChangesNothing(['account_not_money'], fn () => $this->makeMatch(['account_id' => $account->id, 'bank_lines' => [['id' => 1, 'attempt' => 0]]]));
    }
}
