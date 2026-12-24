<?php

namespace Tests\Feature\Banking;

use App\Banking\BankImports;
use App\Banking\BankRecordings;
use App\Banking\BankRules;
use App\Banking\ConfirmedMatch;
use App\Banking\RecordAs;
use App\Banking\RuleToRemember;
use App\Banking\SuggestedRecording;
use App\Contacts\Contacts;
use App\Ledger\ChartOfAccounts;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\Expense;
use App\Models\Transfer;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBankRules;
use Tests\TestCase;

/**
 * What the bank rules suggest (App\Banking\BankRuleSuggestions), recorded by a
 * person one by one and as a list (BankRecordings), never offered again once
 * undone, and the rule made from what was recorded by hand (RuleToRemember).
 */
class BankRuleSuggestionsTest extends TestCase
{
    use MakesBankRules;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    /** @param list<array<string, mixed>> $forms @return list<ConfirmedMatch> */
    private function recordEach(array $forms): array
    {
        return app(BankRecordings::class)->recordEach($forms);
    }

    /** @return array<string, array{array<string, mixed>, string, int, bool}> the rule, the bank's words, the amount, whether it fits */
    public static function fits(): array
    {
        $in = ['kind' => 'transfer', 'to_account_id' => '1020', 'direction' => 'in'];

        return [
            'contains' => [[], 'POS 0812 QUARRY PARKING 0411', -750, true],
            'without case' => [['text' => 'quarry Parking'], 'Pos Quarry PARKING', -750, true],
            'without case beyond English' => [['text' => 'CAFÉ ÉTOILE'], 'pos café étoile', -750, true],
            'over runs of spaces' => [[], 'QUARRY   PARKING', -750, true],
            'not in the words' => [[], 'QUARRY  GARAGE', -750, false],
            'a sign of a pattern is itself' => [['text' => '50% OFF_'], 'NOW 500 OFFER', -750, false],
            'starts with' => [['how' => 'starts_with'], 'quarry parking 0411', -750, true],
            'does not start with' => [['how' => 'starts_with'], 'POS QUARRY PARKING', -750, false],
            'is exactly' => [['how' => 'exactly'], 'Quarry Parking', -750, true],
            'is more than that' => [['how' => 'exactly'], 'QUARRY PARKING 0411', -750, false],
            'money out only' => [[], 'QUARRY PARKING', 750, false],
            'money in only' => [$in, 'QUARRY PARKING', 750, true],
            'money in only, not out' => [$in, 'QUARRY PARKING', -750, false],
            'either, in' => [['direction' => 'either'] + $in, 'QUARRY PARKING', 750, true],
            'either, out' => [['direction' => 'either'] + $in, 'QUARRY PARKING', -750, true],
            'the exact amount' => [['amount_minor' => 750], 'QUARRY PARKING', -750, true],
            'a cent off it' => [['amount_minor' => 751], 'QUARRY PARKING', -750, false],
            'the exact amount, in' => [['amount_minor' => 750] + $in, 'QUARRY PARKING', 750, true],
            'any account' => [['account_id' => null], 'QUARRY PARKING', -750, true],
            'another account' => [['account_id' => '1020'], 'QUARRY PARKING', -750, false],
            'a transfer to the line\'s own account' => [['account_id' => null, 'kind' => 'transfer', 'to_account_id' => '1010'], 'QUARRY PARKING', -750, false],
        ];
    }

    /** @param array<string, mixed> $rule */
    #[DataProvider('fits')]
    public function test_a_rule_speaks_for_the_lines_it_fits(array $rule, string $words, int $amount, bool $fits): void
    {
        foreach (['account_id', 'to_account_id'] as $field) {
            if (is_string($rule[$field] ?? null)) {
                $rule[$field] = $this->accountId($rule[$field]);
            }
        }

        $made = $this->makeRule($rule);
        [$line] = $this->bankLines([['2027-05-06', $amount, $words]]);
        $before = $this->digestOfTheBank();
        $this->assertSame($fits ? [$line->id => $made->id] : [], $this->ruleOfEach());
        $this->assertSame($before, $this->digestOfTheBank(), 'to suggest writes nothing');
    }

    public function test_the_first_rule_in_the_persons_order_speaks_and_says_so(): void
    {
        $wide = $this->makeRule(['text' => 'QUARRY', 'memo' => null]);
        $narrow = $this->makeRule(['amount_minor' => 123456, 'contact_id' => $this->vendor()->id]);
        [$one, $two] = $this->bankLines([['2027-05-06', -123456, 'QUARRY PARKING'], ['2027-05-07', -750, 'QUARRY PARKING']]);
        $this->assertSame([$one->id => $wide->id, $two->id => $wide->id], $this->ruleOfEach());

        app(BankRules::class)->reorder([$narrow->id, $wide->id], [$wide->id, $narrow->id]);
        [$first, $second] = $this->byRules()->lines;
        $this->assertSame([$narrow->id, 1, 'the description contains QUARRY PARKING, the amount is exactly $1,234.56, and money goes out'], [$first->ruleId, $first->place, $first->why]);
        $this->assertSame([$wide->id, 2, 'the description contains QUARRY, and money goes out'], [$second->ruleId, $second->place, $second->why]);

        // Removed, it says nothing, and the next one speaks.
        app(BankRules::class)->remove($narrow);
        $this->assertSame([$one->id => $wide->id, $two->id => $wide->id], $this->ruleOfEach());
        app(BankRules::class)->remove($wide);
        $this->assertSame([], $this->ruleOfEach());
    }

    public function test_the_form_is_the_banks_with_the_rules_vendor_account_and_memo(): void
    {
        $this->makeRule(['contact_id' => $this->vendor()->id]);
        $this->makeRule(['text' => 'SWEEP', 'kind' => 'transfer', 'direction' => 'either', 'to_account_id' => $this->accountId('1020'), 'memo' => null]);
        $this->makeRule(['text' => 'CREDIT', 'kind' => 'vendor_refund', 'direction' => 'in', 'contact_id' => $this->vendor()->id, 'to_account_id' => $this->accountId('5010'), 'how' => 'starts_with']);
        $long = 'SWEEP '.str_repeat('é', 600);
        $lines = $this->bankLines([['2027-05-06', -750, 'QUARRY PARKING', '1301'], ['2027-05-06', -4200, 'SWEEP OUT'], ['2027-05-06', 4300, 'SWEEP IN'], ['2027-05-06', 500, 'CREDIT 7'], ['2027-05-06', -100, 'NOBODY KNOWS'], ['2027-05-06', -9900, $long]]);
        $found = array_column($this->byRules()->lines, null, 'bankLineId');
        [$checking, $savings, $vendor] = [$this->accountId('1010'), $this->accountId('1020'), $this->vendor()->id];

        $this->assertSame([$lines[0]->id, $lines[1]->id, $lines[2]->id, $lines[3]->id, $lines[5]->id], array_keys($found), 'a line no rule fits is not here');
        $fields = static fn (int $at): array => $found[$lines[$at]->id]->fields;
        $this->assertEquals(['amount_minor' => 750, 'account_id' => $checking, 'expense_date' => '2027-05-06', 'memo' => 'Parking', 'method' => 'check', 'reference' => '1301', 'contact_id' => $vendor, 'lines' => [['account_id' => $this->accountId('6030'), 'amount_minor' => 750, 'memo' => null]]], $fields(0));
        $this->assertEquals(['amount_minor' => 4200, 'from_account_id' => $checking, 'to_account_id' => $savings, 'transfer_date' => '2027-05-06', 'memo' => 'SWEEP OUT', 'reference' => null], $fields(1));
        $this->assertEquals(['amount_minor' => 4300, 'from_account_id' => $savings, 'to_account_id' => $checking, 'transfer_date' => '2027-05-06', 'memo' => 'SWEEP IN', 'reference' => null], $fields(2));
        $this->assertSame([RecordAs::VendorRefund, $vendor, 'the description starts with CREDIT, and money comes in'], [$found[$lines[3]->id]->kind, $fields(3)['contact_id'], $found[$lines[3]->id]->why]);
        $this->assertSame(['the description contains SWEEP', mb_substr($long, 0, 500)], [$found[$lines[5]->id]->why, $fields(5)['memo']], 'a memo is cut to what one may hold');

        $recorded = $this->recordEach($this->byRules()->toRecord());
        $this->assertCount(5, array_filter($recorded, static fn (ConfirmedMatch $of): bool => $of->match?->rule_id !== null));
        $this->assertSame([], $this->byRules()->lines);
        $this->assertTheBooksHold();
    }

    public function test_a_line_in_closed_books_is_suggested_on_the_first_open_date(): void
    {
        DB::table('bank_start_removals')->insert(['bank_start_id' => DB::table('bank_starts')->max('id'), 'removed_at' => '2027-05-10 12:00:00', 'removed_by' => 1]);
        $this->giveStart($this->startForm(['start_date' => '2026-11-30']), 'earlier');
        $this->makeRule();
        $this->bankLines([['2026-12-20', -4200, 'QUARRY PARKING'], ['2027-05-06', -4200, 'QUARRY PARKING']]);
        $this->assertSame(['2027-01-01', '2027-05-06'], array_map(static fn (SuggestedRecording $line): string => $line->fields['expense_date'], $this->byRules()->lines));
        $this->assertSame([null, null], array_column($this->recordEach($this->byRules()->toRecord()), 'refused'));
    }

    public function test_what_is_in_the_books_already_is_offered_first(): void
    {
        $rule = $this->makeRule();
        [$known, $new] = $this->bankLines([['2027-05-06', -4200, 'QUARRY PARKING'], ['2027-05-06', -750, 'QUARRY PARKING']]);
        $expense = $this->recordExpense($this->expenseForm(['account_id' => $this->accountId('1010'), 'amount_minor' => 4200, 'method' => 'other', 'expense_date' => '2027-05-05']), 'known');
        $this->assertSame([$new->id => $rule->id], $this->ruleOfEach());
        $this->voidOf($expense, '2027-05-05');
        $this->assertSame([$known->id => $rule->id, $new->id => $rule->id], $this->ruleOfEach(), 'nothing in the books agrees any more');

        // A line that no longer counts is nobody's.
        app(BankImports::class)->takeOff($known->bank_import_id, 'Another account\'s');
        $this->assertSame([], $this->ruleOfEach());
    }

    public function test_a_rule_whose_vendor_or_account_was_retired_still_speaks_and_says_why_not(): void
    {
        $vendor = $this->customerOnly();
        $rule = $this->makeRule(['contact_id' => $vendor->id]);
        $this->makeRule(['text' => 'QUARRY']);
        [$line] = $this->bankLines([['2027-05-06', -750, 'QUARRY PARKING']]);
        $form = $this->byRules()->toRecord();
        app(Contacts::class)->retire($vendor);
        [$told] = $this->byRules()->lines;
        $this->assertSame([$line->id, $rule->id, ['vendor_retired']], [$told->bankLineId, $told->ruleId, array_column($told->refusals, 'reason')]);
        $this->assertSame([], $this->byRules()->toRecord(), 'and is not among those to record together');

        // The form shown before is refused by the expense's own service.
        $before = $this->digestOfTheBank();
        $this->assertSame(['vendor_retired'], $this->recordEach($form)[0]->refused?->reasons());
        $this->assertSame($before, $this->digestOfTheBank());
        app(ChartOfAccounts::class)->retire($this->accountId('6030'));
        $this->assertSame(['vendor_retired', 'retired_account'], array_column($this->byRules()->lines[0]->refusals, 'reason'));
    }

    public function test_one_is_recorded_with_its_rule_and_undone_is_not_offered_again(): void
    {
        $rule = $this->makeRule();
        [$line] = $this->bankLines([['2027-05-06', -750, 'QUARRY PARKING']]);
        $form = $this->byRules()->lines[0]->form();
        $record = fn (int $attempt, ?int $rule, string $kind = 'expense'): BankMatch => app(BankRecordings::class)->record($line, RecordAs::from($kind), $kind === 'expense' ? $form['fields'] : $this->fieldsOf(RecordAs::Transfer, -750), $attempt, $rule);
        $match = $record(0, $rule->id);
        $expense = $this->documentOf($match);
        $this->assertInstanceOf(Expense::class, $expense);
        $this->assertSame(['recorded', $rule->id, 'Parking', 750], [$match->made, $match->rule_id, $expense->memo, $expense->amount_minor]);
        $history = json_decode((string) DB::table('activity_history')->where('subject_type', 'bank_match')->orderByDesc('id')->value('new_values'), true);
        $this->assertSame($rule->id, $history['rule_id']);
        $before = $this->digestOfTheBank();
        $this->assertSame([$match->id, $before], [$record(0, $rule->id)->id, $this->digestOfTheBank()], 'the form twice records once');

        // Off, the expense still in the books is a match to offer; void, nothing is, and the rule stays silent.
        $this->takeOff($match);
        $this->assertSame([[], 1], [$this->ruleOfEach(), count($this->suggested()[$line->id])]);
        $this->voidAny($expense, '2027-05-06');
        $this->assertSame([[], []], [$this->ruleOfEach(), $this->suggested()[$line->id]]);
        app(BankRules::class)->change($rule, ['memo' => 'Something else']);
        $this->assertSame([], $this->ruleOfEach(), 'whatever it says since');
        $this->assertChangesNothing(['bank_rule_undone'], fn () => $record(1, $rule->id), 'was undone before');
        $this->assertChangesNothing(['unknown_bank_rule'], fn () => $record(1, 99), 'Record it by hand.');

        // On another line it speaks, and on this one the next rule may.
        [$another] = $this->bankLines([['2027-05-07', -750, 'QUARRY PARKING']]);
        $next = $this->makeRule(['text' => 'QUARRY']);
        $this->assertSame([$line->id => $next->id, $another->id => $rule->id], $this->ruleOfEach());
        $again = $this->byRules()->lines[0];
        $this->assertSame([1, 2], [$again->attempt, $again->place]);
        $this->assertSame($next->id, $this->recordEach([$again->form()])[0]->match?->rule_id);
        $this->assertTheBooksHold();
    }

    public function test_undone_by_hand_or_by_another_rule_leaves_a_rule_its_say(): void
    {
        $rule = $this->makeRule();
        [$line] = $this->bankLines([['2027-05-06', -750, 'QUARRY PARKING']]);
        $match = $this->recordFrom($line, RecordAs::Expense);
        $this->assertNull($match->rule_id);
        $this->takeOff($match);
        $this->voidAny($this->documentOf($match), '2027-05-06');
        $this->assertSame([$line->id => $rule->id], $this->ruleOfEach());
        $this->assertSame(1, $this->byRules()->lines[0]->attempt);
    }

    public function test_a_list_is_recorded_line_by_line_and_one_refused_leaves_the_rest(): void
    {
        $rule = $this->makeRule();
        $lines = $this->bankLines([['2027-05-04', -750, 'QUARRY PARKING'], ['2027-05-05', -800, 'QUARRY PARKING'], ['2027-05-06', -850, 'QUARRY PARKING'], ['2027-05-07', -900, 'QUARRY PARKING']]);
        $forms = $this->byRules()->toRecord();
        $this->assertCount(4, $forms);

        // One line is matched meanwhile, and one is a form of no line; the rule is changed and removed, and what the person saw is what is recorded.
        $this->makeMatch($this->matchForm([$lines[1]], [$this->moneyLine('2027-05-05', -800)]));
        app(BankRules::class)->change($rule, ['memo' => 'Not seen', 'to_account_id' => $this->accountId('5010')]);
        app(BankRules::class)->remove($rule);
        $forms[] = ['bank_line' => 99999] + $forms[0];
        $entries = DB::table('ledger_entries')->count();
        $done = $this->recordEach($forms);
        $this->assertSame([null, ['bank_line_matched'], null, null, ['bank_line_not_counted']], array_map(static fn (ConfirmedMatch $of): ?array => $of->refused?->reasons(), $done));
        $this->assertSame($entries + 3, DB::table('ledger_entries')->count());
        $this->assertSame([[$rule->id, 'Parking', 750, '6030'], [$rule->id, 'Parking', 850, '6030'], [$rule->id, 'Parking', 900, '6030']], array_map(function (ConfirmedMatch $of): array {
            $expense = $of->match === null ? null : $this->documentOf($of->match);
            $this->assertInstanceOf(Expense::class, $expense);

            return [$of->match?->rule_id, $expense->memo, $expense->amount_minor, $this->postedLines($expense->entry_id)[1][0]];
        }, [$done[0], $done[2], $done[3]]));

        // The same list again answers the same, and writes nothing.
        $before = $this->digestOfTheBank();
        $ids = static fn (array $done): array => array_map(static fn (ConfirmedMatch $of): array => [$of->match?->id, $of->refused?->reasons()], $done);
        $this->assertSame($ids($done), $ids($this->recordEach($forms)));
        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertSame([], $this->recordEach([]));
        $this->assertTheBooksHold();
    }

    public function test_a_change_before_recording_keeps_the_rule(): void
    {
        $rule = $this->makeRule();
        $this->bankLines([['2027-05-06', -750, 'QUARRY PARKING']]);
        $form = $this->byRules()->lines[0]->form();
        $form['fields'] = ['memo' => 'Parking at the client\'s', 'expense_date' => '2027-05-05'] + $form['fields'];
        $match = $this->recordEach([$form])[0]->match;
        $this->assertSame([$rule->id, 'Parking at the client\'s'], [$match?->rule_id, $match === null ? null : $this->documentOf($match)->getAttribute('memo')]);
    }

    public function test_it_asks_the_same_few_queries_whatever_there_is(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->byRules();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->makeRule(['contact_id' => $this->vendor()->id]);
        $this->bankLines([['2027-05-06', -750, 'QUARRY PARKING']]);
        $few = $count();

        foreach (range(1, 12) as $i) {
            $this->makeRule(['text' => "SHOP {$i}", 'contact_id' => $this->vendor()->id]);
        }

        $this->bankLines(array_map(static fn (int $i): array => ['2027-05-07', -1000 - $i, 'SHOP '.($i % 12 + 1)], range(1, 40)));
        $this->assertCount(41, $this->byRules()->lines);
        $this->assertSame($few, $count());
    }

    public function test_remember_this_fills_in_a_rule_and_keeps_nothing(): void
    {
        $remember = static fn (BankMatch $match): ?array => app(RuleToRemember::class)->of($match);
        [$one, $two, $out, $in] = $this->bankLines([['2027-05-04', -750, 'POS  QUARRY   PARKING'], ['2027-05-05', 900, 'KEYLINE CREDIT'], ['2027-05-06', -4200, 'SWEEP'], ['2027-05-07', 4300, 'SWEEP BACK '.str_repeat('X', 300)]]);
        $line = fn (string $code, int $amount): array => [['account_id' => $this->accountId($code), 'amount_minor' => $amount]];

        $byHand = $this->recordFrom($one, RecordAs::Expense, ['memo' => 'Parking', 'method' => 'other', 'lines' => $line('6030', 750)]);
        $before = $this->digestOfTheBank();
        $fields = $remember($byHand);
        $this->assertEquals($this->ruleForm(['text' => 'POS QUARRY PARKING']), $fields);
        $this->assertSame($before, $this->digestOfTheBank(), 'nothing is kept until the person says so');

        // Made, it speaks for the next such line, and is not offered a second time.
        $rule = app(BankRules::class)->make((array) $fields);
        [$next] = $this->bankLines([['2027-05-08', -950, 'POS QUARRY PARKING 77']]);
        $this->assertSame([$next->id => $rule->id], $this->ruleOfEach());
        $this->assertNull($remember($byHand), 'a rule says it already');
        app(BankRules::class)->remove($rule);
        $this->assertNotNull($remember($byHand));

        // Whichever kind and way; the bank's own words are no memo of the rule's.
        $vendor = $this->vendor()->id;
        $this->assertEquals(
            ['account_id' => $this->accountId('1010'), 'how' => 'contains', 'text' => 'KEYLINE CREDIT', 'direction' => 'in', 'amount_minor' => null, 'kind' => 'vendor_refund', 'contact_id' => $vendor, 'to_account_id' => $this->accountId('5010'), 'memo' => null],
            $remember($this->recordFrom($two, RecordAs::VendorRefund, ['contact_id' => $vendor, 'memo' => 'KEYLINE CREDIT', 'method' => 'other', 'lines' => $line('5010', 900)])),
        );
        $sent = $this->recordFrom($out, RecordAs::Transfer, ['to_account_id' => $this->accountId('1020')]);
        $came = $this->recordFrom($in, RecordAs::Transfer, ['from_account_id' => $this->accountId('1020')]);
        $this->assertInstanceOf(Transfer::class, $this->documentOf($sent));
        $this->assertSame([['out', $this->accountId('1020')], ['in', $this->accountId('1020')]], array_map(static fn (BankMatch $match): array => [$remember($match)['direction'] ?? null, $remember($match)['to_account_id'] ?? null], [$sent, $came]));
        $this->assertSame(255, mb_strlen((string) ($remember($came)['text'] ?? '')));

        foreach ([$sent, $came] as $match) {
            $this->assertNotNull(app(BankRules::class)->make((array) $remember($match))->id, 'what is filled in can be made');
        }
    }

    public function test_remember_this_is_not_offered_where_a_rule_could_not_say_it(): void
    {
        $remember = static fn (BankMatch $match): ?array => app(RuleToRemember::class)->of($match);
        $this->makeRule(['text' => 'BY RULE']);
        [$split, $tax, $ruled, $matched, $off] = $this->bankLines([['2027-05-04', -750, 'SPLIT'], ['2027-05-04', -504, 'TAX'], ['2027-05-04', -600, 'BY RULE'], ['2027-05-04', -700, 'MATCHED'], ['2027-05-04', -800, 'OFF']]);
        $line = fn (string $code, int $amount): array => ['account_id' => $this->accountId($code), 'amount_minor' => $amount];

        $this->assertNull($remember($this->recordFrom($split, RecordAs::Expense, ['method' => 'other', 'lines' => [$line('6030', 700), $line('5010', 50)]])), 'several lines');
        $this->assertNull($remember($this->recordFrom($tax, RecordAs::SalesTaxPayment)), 'a kind no rule suggests');
        $match = $this->recordEach($this->byRules()->toRecord())[0]->match;
        $this->assertSame($ruled->id, $match?->lines()->whereNotNull('bank_line_id')->value('bank_line_id'));
        $this->assertNull($match === null ? [] : $remember($match), 'a rule said it');
        $this->assertNull($remember($this->makeMatch($this->matchForm([$matched], [$this->moneyLine('2027-05-04', -700)]))), 'nothing was recorded');
        $undone = $this->recordFrom($off, RecordAs::Expense);
        $this->assertNotNull($remember($undone));
        $this->takeOff($undone);
        $this->assertNull($remember($undone), 'it was undone');
        $this->assertSame(5, BankLine::query()->count());
    }
}
