<?php

namespace Tests\Feature\Banking;

use App\Banking\BankRecordings;
use App\Banking\BankRules;
use App\Banking\RecordAs;
use App\Models\BankMatch;
use App\Models\BankRule;
use App\Models\Expense;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBankRules;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * Two people at once around the bank rules. No key of the database keeps an
 * order whole, nor a rule from being made twice, so the ledger's lock is all
 * that does.
 *
 * On MySQL and MariaDB (skipped on SQLite, which lets one writer in at a time)
 * the second is a process of its own (Tests\Support\StartsASecondWriter). One
 * after the other, the same is in BankRulesTest and BankRuleSuggestionsTest.
 */
class BankRulesTwoProcessTest extends TestCase
{
    use MakesBankRules;
    use RunsOnEngines;
    use StartsASecondWriter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlFamily();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    public function test_two_people_reordering(): void
    {
        [$a, $b, $c] = array_map(fn (string $text): int => $this->makeRule(['text' => $text])->id, ['A', 'B', 'C']);
        $order = static fn (array $wanted): array => ['do' => 'reorder_rules', 'wanted' => $wanted, 'seen' => [$a, $b, $c]];

        DB::beginTransaction();
        app(BankRules::class)->reorder([$c, $a, $b], [$a, $b, $c]);
        $this->assertTheSecondWriterWasRefused(['bank_rules_changed'], $this->answerAfterCommitting($order([$b, $a, $c])), 'another order from the same page');
        $this->assertSame([[$c, 1], [$a, 2], [$b, 3]], BankRule::query()->orderBy('sort_order')->get()->map(static fn (BankRule $rule): array => [$rule->id, $rule->sort_order])->all());

        // The same move by both is made once.
        DB::beginTransaction();
        app(BankRules::class)->reorder([$a, $b, $c], [$c, $a, $b]);
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(['wanted' => [$a, $b, $c], 'seen' => [$c, $a, $b]] + $order([])), 'the same order');
        $this->assertSame([[$a, $b, $c], 2], [$answer['ids'], DB::table('activity_history')->where('action', 'bank_rule.reordered')->count()]);
        $this->assertTheBooksHold();
    }

    public function test_a_rule_made_while_the_order_changes_and_the_same_rule_made_twice(): void
    {
        [$a, $b] = [$this->makeRule(['text' => 'A'])->id, $this->makeRule(['text' => 'B'])->id];
        DB::beginTransaction();
        $new = $this->makeRule(['text' => 'C'])->id;
        $this->assertTheSecondWriterWasRefused(['bank_rules_changed'], $this->answerAfterCommitting(['do' => 'reorder_rules', 'wanted' => [$b, $a], 'seen' => [$a, $b]]), 'an order without the rule just made');

        DB::beginTransaction();
        $same = $this->makeRule(['text' => 'D'])->id;
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(['do' => 'make_rule', 'fields' => $this->ruleForm(['text' => 'D'])]), 'the same rule');
        $this->assertSame([$same, [$a, $b, $new, $same]], [$answer['id'], app(BankRules::class)->inOrder()->modelKeys()]);
        $this->assertTheBooksHold();
    }

    /** The list's line that somebody matched by hand is refused, and the others are recorded. */
    public function test_a_list_while_one_of_its_lines_is_matched_by_hand(): void
    {
        $rule = $this->makeRule();
        $lines = $this->bankLines([['2027-05-04', -750, 'QUARRY PARKING'], ['2027-05-05', -800, 'QUARRY PARKING'], ['2027-05-06', -850, 'QUARRY PARKING']]);
        $forms = $this->byRules()->toRecord();
        $money = $this->moneyLine('2027-05-04', -750);
        DB::beginTransaction();
        $this->makeMatch($this->matchForm([$lines[0]], [$money]));
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(['do' => 'record_lines', 'forms' => $forms]), 'the list');
        $this->assertSame([['bank_line_matched'], null, null], array_column($answer, 'refused'));
        $this->assertSame([2, 3, 2], [Expense::query()->count(), BankMatch::query()->count(), BankMatch::query()->where('rule_id', $rule->id)->count()]);
        $this->assertTheBooksHold();
    }

    public function test_a_match_by_hand_while_the_list_records_its_line(): void
    {
        $this->makeRule();
        [$line] = $this->bankLines([['2027-05-04', -750, 'QUARRY PARKING']]);
        $forms = $this->byRules()->toRecord();
        $order = ['do' => 'match_bank_lines', 'fields' => $this->matchForm([$line], [$this->moneyLine('2027-05-04', -750)]), 'key' => md5('second')];
        [$done, $answer] = $this->answerAtTheLedger($order, static fn (): array => app(BankRecordings::class)->recordEach($forms), 'a list and a match by hand');
        $this->assertNotNull($done[0]->match);
        $this->assertTheSecondWriterWasRefused(['bank_line_matched'], $answer, 'a match of a line just recorded');
        $this->assertTheBooksHold();
    }

    /** A rule's row holds its vendor's by a key, so it asks for the vendor first, as an expense does; the ledger first would be a deadlock. */
    public function test_a_rule_that_names_a_vendor_while_an_expense_of_theirs_is_recorded(): void
    {
        [$line] = $this->bankLines([['2027-05-06', -4200]]);
        $order = ['do' => 'record_from_line', 'line' => $line->id, 'kind' => 'expense', 'fields' => $this->fieldsOf(RecordAs::Expense, -4200), 'attempt' => 0];
        [$rule, $answer] = $this->answerAtTheLedger($order, fn (): BankRule => $this->makeRule(['contact_id' => $this->vendor()->id]), 'a rule and an expense of one vendor');
        $this->assertTheSecondWriterWentThrough($answer, 'the expense');
        $this->assertSame([1, $this->vendor()->id], [Expense::query()->count(), $rule->contact_id]);
        $this->assertTheBooksHold();
    }
}
