<?php

namespace Tests\Feature\Banking;

use App\Banking\BankBalance;
use App\Banking\BankImports;
use App\Banking\BankMatches;
use App\Banking\BankRecordings;
use App\Banking\BankRules;
use App\Banking\BankRuleSuggestions;
use App\Banking\BankStartReading;
use App\Banking\BankSuggestions;
use App\Banking\Deposits;
use App\Banking\ImportTicks;
use App\Banking\IncomingLine;
use App\Banking\MoneyItem;
use App\Banking\ReadStatement;
use App\Banking\Reconciliations;
use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Banking\RuleToTry;
use App\Banking\StatementReading;
use App\Banking\UndepositedFunds;
use App\Expenses\ExpenseVoids;
use App\Invoicing\DocumentVoids;
use App\Ledger\Dates;
use App\Ledger\Reversal;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankRule;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\DepositLine;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use App\Models\Reconciliation;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesDeposits;
use Tests\Support\ReplaysLarkspurBank;
use Tests\Support\WatchesWrites;
use Tests\TestCase;

/**
 * The bank fixture's matches (tests/Support/LarkspurBank) made through the
 * service in its order, on the three earlier fixtures replayed and its own
 * documents recorded, those the bank showed first from the bank's own line,
 * compared with expected.json row by row; each attempt about a match, about
 * recording from a line, about a void once the bank has the entry and about a
 * payment the bank returned, at its place; and what is suggested once each file
 * is in.
 *
 * Its payments into undeposited funds and its deposits are recorded through
 * their own services, and every deposit, payment, void and entry of the
 * fixture's is compared with the rows.
 *
 * Its rule is made through BankRules, the two parking charges are recorded as
 * it suggests them, and what it says and which lines it fits are compared too.
 *
 * Its statements are finished through Reconciliations with its closing
 * balances, and each statement's row and its report, read again when the whole
 * story is over, are compared with the fixture's figures, as are the balances
 * of every day and the four cases of the formula the story itself has not.
 */
class BankMatchesFixtureTest extends TestCase
{
    use MakesDeposits;
    use ReplaysLarkspurBank;
    use RunsOnEngines;
    use WatchesWrites;

    /** @var array<string, int> import event key => bank_imports id */
    private array $imports = [];

    /** @var array<string, int> the event that made a match => bank_matches id */
    private array $made = [];

    /** @var array<string, array<string, mixed>> the event that made a match => its form */
    private array $forms = [];

    /** @var array<string, int> rule event key => bank_rules id */
    private array $rules = [];

    /** @var array<string, array<string, mixed>> the event that recorded what a rule suggested => the form it was sent as */
    private array $byRule = [];

    /** @var list<string> */
    private array $tried = [];

    /** @var array<string, int> the event that finished a statement => reconciliations id */
    private array $finished = [];

    /** The story, as far as an event when one is named. */
    private function replayTheStory(?string $before = null): void
    {
        $this->readTheBankFixture();
        $this->replayLarkspurExpenses();
        $drafts = [];

        foreach ($this->bank['events'] as $event) {
            if ($event['key'] === $before) {
                return;
            }

            $this->travelTo("{$event['done_on']} 12:00:00");
            isset($event['from_line']) ? $this->fromTheLine($event) : match ($event['type']) {
                'bank_start' => $this->startFromTheFixture($event),
                'payment', 'invoice' => $this->replayEvent($event, $drafts),
                'expense', 'vendor_refund' => $this->replayedExpenses[$event['key']] = $this->recordFromTheFixture($event['type'], $event, $event['key'])->id,
                'transfer' => $this->replayedTransfers[$event['key']] = $this->transferFromTheFixture($event, $event['key'])->id,
                'deposit' => $this->depositFromTheFixture($event),
                'import' => $this->import($event),
                'typed_lines' => $this->imports[$event['key']] = (int) app(BankImports::class)->type($this->accountId($event['account']), $this->typed($event['lines']), new ImportTicks, md5($event['key']))->import?->id,
                'import_removal' => app(BankImports::class)->takeOff($this->imports[$event['import']], $event['reason']),
                'match' => $this->matched($event['key'], $this->formOf($event)),
                'match_removal' => app(BankMatches::class)->takeOff($this->made[$event['match']], $event['reason']),
                'reconcile' => $this->finished[$event['key']] = $this->finish($event, $event['key'])->id,
                'rule' => $this->rules[$event['key']] = app(BankRules::class)->make($this->ruleOf($event))->id,
            };

            $this->suggestionsAfter($event['key']);

            foreach ($this->bank['not_posted'] as $attempt) {
                if ($attempt['after'] === $event['key']) {
                    $this->travelTo("{$attempt['attempted_on']} 12:00:00");
                    $this->attempt($attempt);
                }
            }
        }
    }

    public function test_the_fixtures_matches_attempts_and_suggestions(): void
    {
        $this->replayTheStory();
        $this->assertTheMatchesAreTheFixtures();
        $this->assertTheStatementsAreTheFixtures();
        $this->assertTheRulesAreTheFixtures();
        $this->assertTheDepositsAreTheFixtures();
        $this->assertSame([
            'reverse-journal-settled', 'deposit-form-twice', 'void-hollis-in-deposit', 'money-line-twice', 'bank-line-twice', 'match-removal-twice', 'form-of-an-earlier-attempt', 'match-form-of-an-earlier-attempt',
            'start-item-by-its-line', 'settled-line-in-a-match', 'match-form-twice', 'void-rent-while-matched', 'take-off-import-with-match', 'record-form-twice', 'return-form-twice',
            'finish-with-one-unmatched', 'closing-a-cent-off', 'reconcile-form-twice', 'end-date-before-the-last', 'end-date-the-same', 'take-off-match-reconciled', 'void-rent-reconciled',
            'reverse-journal-under-a-statement', 'match-across-accounts', 'match-a-cent-off', 'return-hollis-twice', 'void-deposit-under-a-return', 'void-return-row', 'undo-august-under-september',
        ], $this->tried);
        $this->assertSame(['1010' => [], '1020' => [], '2010' => []], array_map(fn (int $account): array => app(BankSuggestions::class)->read($account)->lines, ['1010' => $this->accountId('1010'), '1020' => $this->accountId('1020'), '2010' => $this->accountId('2010')]), 'nothing is left to match');

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('PASS: 3 bank starts checked', $output);
        $this->assertStringContainsString('PASS: 6 bank imports checked', $output);
        $this->assertStringContainsString('PASS: 19 bank matches checked; the two sides of each are equal to the cent, on one account, and no line is in two.', $output);
        $this->assertStringContainsString('PASS: 2 deposits and 1 returned payment checked;', $output);
        $this->assertStringContainsString('PASS: 1 bank rule checked;', $output);
        $this->assertStringContainsString('PASS: 4 finished statements checked;', $output);
    }

    /** The ids of rows rolled back are not given back on MySQL and MariaDB, so what the fixture says of later ids holds only when there are none (R30). */
    public function test_the_story_puts_no_row_in_and_takes_it_back(): void
    {
        $this->assertSame([], $this->insertsRolledBackIn(fn () => $this->replayTheStory()));
        $this->assertContains('form-of-an-earlier-attempt', $this->tried);
    }

    public function test_the_fixtures_cases_of_the_formula(): void
    {
        $this->replayTheStory('rec-checking-aug');
        $this->travelTo('2027-10-01 12:00:00');

        foreach ($this->expected['formula_cases'] as $name => $case) {
            DB::beginTransaction();
            $typed = [];

            foreach ($case['bank_lines'] as $date => $amount) {
                $typed[] = ['date' => $date, 'amount_minor' => $amount, 'description' => 'FORMULA CASE', 'check_number' => null];
            }

            $bank = $typed === [] ? [] : app(BankImports::class)->type($this->accountId('1010'), $typed, new ImportTicks, md5($name))->import?->lines()->orderBy('id')->get()->all() ?? [];
            $money = [];

            foreach ($case['money_lines'] as $date => $amount) {
                $money[] = $this->moneyLine($date, $amount);
            }

            $this->makeMatch(['reason' => $bank === [] ? 'A formula case' : null] + $this->matchForm($bank, $money), "case {$name}");
            $statement = app(Reconciliations::class)->finish(['account_id' => $this->accountId('1010'), 'end_date' => $case['end_date'], 'closing_minor' => $case['bank']], md5("finish {$name}"));
            $this->assertSame(
                [$case['bank'], $case['books'], $case['outstanding_total'], $case['outstanding_count'], $case['straddling_total']],
                [$statement->closing_minor, $statement->book_minor, $statement->outstanding_minor, $statement->outstanding_count, $statement->straddling_minor],
                $name,
            );
            $this->assertSame($case['straddling_total'] === 0 ? 0 : 1, $statement->straddling_count, $name);
            [$exit, $output] = $this->artisanRun('anvil:ledger:check');
            $this->assertSame(0, $exit, $output);
            DB::rollBack();
        }
    }

    /** @param array{account: string, end_date: string, closing: array{amount: int, owed: bool}} $form */
    private function finish(array $form, string $key): Reconciliation
    {
        return app(Reconciliations::class)->finish([
            'account_id' => $this->accountId($form['account']), 'end_date' => $form['end_date'], 'closing_minor' => BankBalance::stored($form['closing']['amount'], $form['closing']['owed']),
        ], md5($key));
    }

    /** The rows as they were kept, the reports worked again now that the story is over, and the four balances of every day. */
    private function assertTheStatementsAreTheFixtures(): void
    {
        $reading = app(StatementReading::class);
        $this->assertSame(array_column($this->expected['reconciliations'], 'id', 'key'), $this->finished);

        foreach ($this->expected['reconciliations'] as $says) {
            $row = Reconciliation::query()->with('account')->findOrFail($says['id']);
            $this->assertSame(
                [$says['account'], $says['end_date'], $says['closing'], $says['books'], $says['outstanding_total'], $says['outstanding_count'], $says['straddling_total'], count($says['straddling']), $says['bank_lines'], $says['last_entry_id'], $says['done_on']],
                [$row->account?->code, Dates::plain((string) $row->end_date), $row->closing_minor, $row->book_minor, $row->outstanding_minor, $row->outstanding_count, $row->straddling_minor, $row->straddling_count, $row->bank_line_count, $row->last_entry_id, $row->finished_at->format('Y-m-d')],
                $says['key'],
            );

            $report = $reading->report($row);
            $this->assertNotNull($report);
            $this->assertSame([
                'every_line_matched' => $says['every_line_matched'], 'start_balance' => $says['start_balance'], 'bank_lines' => $says['bank_lines'], 'bank_lines_total' => $says['bank_lines_total'], 'bank_balance' => $says['bank_balance'],
                'balance_agrees' => $says['balance_agrees'], 'books' => $says['books'], 'outstanding' => $says['outstanding'], 'outstanding_total' => $says['outstanding_total'], 'straddling' => $says['straddling'],
                'straddling_total' => $says['straddling_total'], 'recorded_since' => $says['recorded_since'],
            ], [
                'every_line_matched' => $report->unmatched() === [], 'start_balance' => $report->start->bank_minor, 'bank_lines' => $report->bankLineCount, 'bank_lines_total' => $report->comesTo - $report->start->bank_minor, 'bank_balance' => $report->comesTo,
                'balance_agrees' => $report->difference() === 0, 'books' => $report->books, 'outstanding' => array_map(static fn (MoneyItem $item): array => [
                    'entry' => $item->line?->entry->number, 'line_no' => $item->line?->line_no, 'date' => $item->date, 'memo' => $item->line?->entry->memo, 'amount' => $item->amountMinor,
                ], $report->outstanding), 'outstanding_total' => $report->outstandingTotal(), 'straddling' => $report->straddling,
                'straddling_total' => $report->straddlingTotal(), 'recorded_since' => $report->recordedSince,
            ], $says['key']);
            $this->assertTrue($report->addsUp() && $report->canBeFinished(), $says['key']);
        }

        // No statement need end on a day for its figures to be worked out: the fixture has them for every day.
        $this->assertSame(['bank', 'books', 'outstanding', 'straddling'], $this->expected['bank_and_books_by_day']['columns']);

        foreach ($this->expected['bank_and_books_by_day']['accounts'] as $code => $days) {
            $start = app(BankStartReading::class)->standing($this->accountId((string) $code));
            $this->assertNotNull($start);

            foreach ($days as $date => $figures) {
                if ($date > Dates::plain((string) $start->start_date)) {
                    $on = $reading->upTo($start, $date, null);
                    $this->assertSame($figures, [$on->comesTo, $on->books, $on->outstandingTotal(), $on->straddlingTotal()], "{$code} on {$date}");
                }
            }
        }
    }

    /** What the plan's section L names for each bank line, by the numbers of its lines in the books. */
    private function suggestionsAfter(string $event): void
    {
        [$account, $expected, $together] = match ($event) {
            'import-checking-a' => ['1010', [
                // Check 1205 is the item outstanding at the start, and nothing else: check 1206 is of the same amount, but its number differs (R13).
                1 => [[[1], ['item 1'], 'check_number', true]],
                2 => [[[2], ['J-0174 line 1'], 'check_number', true]],
                3 => [[[3], ['J-0179 line 1'], 'amount', true]],
                4 => [[[4, 5], ['J-0181 line 1'], 'group', true]],
                5 => [[[4, 5], ['J-0181 line 1'], 'group', true]],
                6 => [[[6], ['J-0182 line 1', 'J-0183 line 1'], 'day_payments', true]],
                7 => [],
            ], 5],
            'import-checking-b' => ['1010', [8 => [], 9 => [], 10 => [], 11 => [[[11], ['J-0187 line 1'], 'amount', true]], 12 => []], 1],
            'import-card' => ['2010', [
                13 => [[[13], ['J-0180 line 1'], 'amount', true]], 14 => [[[14], ['J-0184 line 1'], 'amount', true]],
                15 => [[[15], ['J-0186 line 1'], 'amount', true]], 16 => [[[16], ['J-0187 line 2'], 'amount', true]],
            ], 4],
            'type-interest-wrong' => ['1020', [17 => []], 0],
            'type-interest' => ['1020', [18 => [[[18], ['J-0193 line 1'], 'amount', true]]], 1],
            'import-checking-sep' => ['1010', [19 => [[[19], ['J-0188 line 1'], 'check_number', true]], 20 => [], 21 => []], 1],
            default => [null, [], 0],
        };

        if ($account === null) {
            return;
        }

        $this->assertSame($expected, array_map(fn (array $answers): array => array_map(fn (array $answer): array => [
            $answer[0], [...array_map($this->nameOf(...), $answer[1]), ...array_map(static fn (int $id): string => "item {$id}", $answer[2])], $answer[3], $answer[4],
        ], $answers), $this->suggested($account)), $event);
        $this->assertCount($together, app(BankSuggestions::class)->read($this->accountId($account))->toConfirm(), "{$event}: to confirm together");
    }

    private function nameOf(int $ledgerLine): string
    {
        $line = LedgerLine::query()->with('entry')->findOrFail($ledgerLine);

        return "{$line->entry->number} line {$line->line_no}";
    }

    /** An expense recorded from the bank's line, or a payment the bank returned by it. @param array<string, mixed> $event */
    private function fromTheLine(array $event): void
    {
        $match = $this->recordFromTheLine($event);
        $this->made[$event['key']] = $match->id;

        if ($event['type'] === 'expense') {
            $this->replayedExpenses[$event['key']] = (int) $match->document_id;
        } elseif ($match->document_type === Deposit::DOCUMENT_TYPE) {
            $this->replayedDeposits[$event['key']] = (int) $match->document_id;
        }
    }

    /** @param array<string, mixed> $event */
    private function recordFromTheLine(array $event): BankMatch
    {
        $line = $this->bankLine($event['from_line']);

        if ($event['type'] === 'returned_payment') {
            return app(ReturnedPayments::class)->record($line, CustomerPayment::query()->findOrFail($this->replayedPayments[$event['payment']]), $event['attempt']);
        }

        if ($event['rule'] !== null) {
            return $this->recordByRule($event, $line);
        }

        // The form starts as the fixture says a form from a line does.
        $form = app(BankRecordings::class)->startingForm($line, RecordAs::from($event['type']));
        $this->assertSame([$event['date'], $this->accountId($event['paid_from']), $event['amount'], $event['method'], $event['reference']], [$form['expense_date'], $form['account_id'], $form['amount_minor'], $form['method'], $form['reference']], $event['key']);
        $this->assertSame($event['memo'], $form['memo'], $event['key']);

        return app(BankRecordings::class)->record($line, RecordAs::from($event['type']), [
            'memo' => $event['memo'],
            'contact_id' => $event['vendor'] === null ? null : $this->customerIds[$event['vendor']],
            'lines' => $this->linesOf($event),
        ] + $form, $event['attempt']);
    }

    /** @param array<string, mixed> $event @return list<array<string, mixed>> */
    private function linesOf(array $event): array
    {
        return array_map(fn (array $line): array => ['account_id' => $this->accountId($line['account']), 'amount_minor' => $line['amount'], 'memo' => $line['memo']], $event['lines']);
    }

    /** What the rule suggests for the line is the fixture's whole form, and is sent as it is; the same event again sends the same form. @param array<string, mixed> $event */
    private function recordByRule(array $event, BankLine $line): BankMatch
    {
        if (! isset($this->byRule[$event['key']])) {
            $all = app(BankRuleSuggestions::class)->read(app(BankSuggestions::class)->read($line->account_id));
            $this->assertCount(1, $all->lines, "{$event['key']}: the rule speaks for this line alone, of those not matched");
            $suggested = $all->lines[0];
            $this->assertSame([$line->id, $this->rules[$event['rule']], 1, $event['type'], $event['attempt'], []], [$suggested->bankLineId, $suggested->ruleId, $suggested->place, $suggested->kind->value, $suggested->attempt, $suggested->refusals]);
            $this->assertEquals([
                'expense_date' => $event['date'], 'account_id' => $this->accountId($event['paid_from']), 'amount_minor' => $event['amount'], 'method' => $event['method'], 'reference' => $event['reference'],
                'memo' => $event['memo'], 'contact_id' => $event['vendor'] === null ? null : $this->customerIds[$event['vendor']], 'lines' => $this->linesOf($event),
            ], $suggested->fields, $event['key']);
            $this->byRule[$event['key']] = $suggested->form();
        }

        [$recorded] = app(BankRecordings::class)->recordEach([$this->byRule[$event['key']]]);

        return $recorded->match ?? throw ($recorded->refused ?? new LogicException('Neither recorded nor refused.'));
    }

    /** @param array<string, mixed> $rule @return array<string, mixed> */
    private function ruleOf(array $rule): array
    {
        return [
            'account_id' => $rule['account'] === null ? null : $this->accountId($rule['account']), 'how' => $rule['how'], 'text' => $rule['text'], 'direction' => $rule['direction'], 'amount_minor' => $rule['amount'],
            'kind' => $rule['kind'], 'contact_id' => $rule['vendor'] === null ? null : $this->customerIds[$rule['vendor']], 'to_account_id' => $this->accountId($rule['to_account']), 'memo' => $rule['memo'],
        ];
    }

    private function assertTheRulesAreTheFixtures(): void
    {
        $lines = BankLine::query()->orderBy('id')->get();
        $this->assertSame($this->expected['rules'], BankRule::query()->with(['account', 'contact', 'toAccount'])->orderBy('id')->get()->map(fn (BankRule $rule): array => [
            'id' => $rule->id, 'key' => array_search($rule->id, $this->rules, true), 'done_on' => $rule->created_at?->format('Y-m-d'), 'order' => $rule->sort_order, 'account' => $rule->account?->code,
            'how' => $rule->how, 'text' => $rule->text, 'direction' => $rule->direction, 'amount' => $rule->amount_minor, 'kind' => $rule->kind, 'vendor' => $rule->contact?->name,
            'to_account' => $rule->toAccount?->code, 'memo' => $rule->memo,
            // Matched or not, as the fixture counts them.
            'speaks_for_bank_lines' => $lines->filter(static fn (BankLine $line): bool => (new RuleToTry($rule, 1))->fits($line->account_id, $line->amount_minor, IncomingLine::words((string) $line->description)))->values()->modelKeys(),
        ])->all());
    }

    /** @param array<string, mixed> $event */
    private function import(array $event): void
    {
        $service = app(BankImports::class);
        $choices = $this->choices($event);
        $id = $service->offer($this->accountId($event['account']), $event['file'], (string) file_get_contents(base_path("tests/Support/LarkspurBank/files/{$event['file']}")))->id;

        if (in_array(ReadStatement::CONFIRM, $service->preview($id, $choices)->read->asks, true)) {
            $service->confirmAccount($id, $choices);
        }

        $this->imports[$event['key']] = (int) $service->import($id, $choices, new ImportTicks($event['unticked']), md5($event['key']))->import?->id;
    }

    /** @param array{import: string, line: int} $line */
    private function bankLine(array $line): BankLine
    {
        $row = array_values(array_filter($this->expected['bank_lines'], static fn (array $row): bool => [$row['import'], $row['line']] === [$line['import'], $line['line']]))[0];
        $found = BankLine::query()->findOrFail($row['id']);
        $this->assertSame([$this->imports[$row['import']], $row['amount']], [$found->bank_import_id, $found->amount_minor]);

        return $found;
    }

    /**
     * A match's form as the fixture writes it, its money named by the event that posted it or by 'numbers' ("J-0185 line 1").
     *
     * @param  array<string, mixed>  $match
     * @return array<string, mixed>
     */
    private function formOf(array $match): array
    {
        $account = $this->accountId($match['account']);
        $numbers = array_column($this->expected['entries'], 'number', 'key');
        $line = function (string $key) use ($numbers, $account): int {
            $lines = LedgerLine::query()->where('entry_id', isset($numbers[$key]) ? LedgerEntry::query()->where('number', $numbers[$key])->sole()->id : Expense::query()->findOrFail($this->replayedExpenses[$key])->entry_id)->orderBy('line_no')->get();

            return ($lines->firstWhere('account_id', $account) ?? $lines->firstOrFail())->id;
        };
        $numbered = static fn (string $name): int => LedgerLine::query()->whereHas('entry', static fn ($entry) => $entry->where('number', substr($name, 0, 6)))->where('line_no', (int) substr($name, 12))->sole()->id;

        return [
            'account_id' => $account,
            'bank_lines' => array_map(fn (array $bank): array => ['id' => $this->bankLine($bank)->id, 'attempt' => $bank['attempt']], $match['bank_lines']),
            'ledger_lines' => isset($match['numbers']) ? array_map($numbered, $match['numbers']) : array_map($line, $match['money']),
            'start_items' => array_map(static fn (string $key): int => (int) DB::table('bank_start_items')->where('ledger_line_id', $line($key))->value('id'), $match['start_items']),
        ];
    }

    /** @param array<string, mixed> $form */
    private function matched(string $key, array $form): void
    {
        $this->forms[$key] = $form;
        $this->made[$key] = $this->makeMatch($form, $key)->id;
    }

    /** @param array<string, mixed> $attempt */
    private function attempt(array $attempt): void
    {
        $removals = array_column(array_filter($this->bank['events'], static fn (array $event): bool => $event['type'] === 'match_removal'), 'match', 'key');
        $events = array_column($this->bank['events'], null, 'key');
        $service = app(BankMatches::class);
        $write = match (true) {
            $attempt['action'] === 'match' => fn () => $this->makeMatch($this->formOf($attempt['match']), $attempt['key']),
            $attempt['action'] === 'match_removal' => fn () => $service->takeOff($this->made[$attempt['match_removal']['match']], $attempt['match_removal']['reason']),
            $attempt['key'] === 'take-off-import-with-match' => fn () => app(BankImports::class)->takeOff($this->imports[$attempt['import_removal']['import']], $attempt['import_removal']['reason']),
            $attempt['action'] === 'repeat' && isset($removals[$attempt['of']]) => fn () => $service->takeOff($this->made[$removals[$attempt['of']]]),
            $attempt['action'] === 'repeat' && str_starts_with($attempt['of'], 'match-') => fn () => $this->makeMatch($this->forms[$attempt['of']], $attempt['of']),
            $attempt['key'] === 'deposit-form-twice' => fn () => $this->depositFromTheFixture(array_column($this->bank['events'], null, 'key')[$attempt['of']]),
            $attempt['action'] === 'void' && isset($this->replayedPayments[$attempt['document']]) => fn () => app(DocumentVoids::class)->voidPayment($this->replayedPayments[$attempt['document']], $attempt['date'], $attempt['reason'], md5($attempt['key'])),
            $attempt['action'] === 'void' && isset($this->replayedDeposits[$attempt['document']]) => fn () => app(Deposits::class)->void($this->replayedDeposits[$attempt['document']], $attempt['date'], $attempt['reason'], md5($attempt['key'])),
            $attempt['action'] === 'void' => fn () => app(ExpenseVoids::class)->voidExpense($this->replayedExpenses[$attempt['document']], $attempt['date'], $attempt['reason'], md5($attempt['key'])),
            $attempt['action'] === 'reverse_entry' => fn () => app(Reversal::class)->reverse(LedgerEntry::query()->where('number', $attempt['entry'])->sole(), $attempt['date']),
            // The fixture gives the line, the kind and the attempt; the rest of the form is any that would do.
            $attempt['action'] === 'record_from_line' => fn () => app(BankRecordings::class)->record($this->bankLine($attempt['record_from_line']['from_line']), RecordAs::from($attempt['record_from_line']['kind']), ['method' => 'check', 'lines' => [['account_id' => $this->accountId('6010'), 'amount_minor' => 85000, 'memo' => null]]], $attempt['record_from_line']['attempt']),
            $attempt['action'] === 'reconcile' => fn () => $this->finish($attempt['reconcile'], $attempt['key']),
            $attempt['action'] === 'repeat' && isset($this->finished[$attempt['of']]) => fn () => $this->finish($events[$attempt['of']], $attempt['of']),
            $attempt['action'] === 'reconciliation_undo' => fn () => app(Reconciliations::class)->undo($this->finished[$attempt['reconciliation_undo']['reconciliation']], $attempt['reconciliation_undo']['reason']),
            $attempt['action'] === 'repeat' && isset($events[$attempt['of']]['from_line']) => fn () => $this->recordFromTheLine($events[$attempt['of']]),
            default => null,
        };

        if ($write === null) {
            return;
        }

        $this->tried[] = $attempt['key'];

        if ($attempt['outcome'] === 'refused') {
            // The fixture names the reasons in alphabetical order, the service in its own.
            $this->assertChangesNothing($attempt['key'] === 'void-return-row' ? ['return_not_voided', 'entry_matched'] : $attempt['refused_because'], $write);

            return;
        }

        $before = $this->digestOfTheBank();

        if ($attempt['key'] === 'deposit-form-twice') {
            $this->assertSame($this->replayedDeposits[$attempt['of']], $write()->getAttribute('id'));
            $this->assertSame($before, $this->digestOfTheBank());

            return;
        }

        if ($attempt['key'] === 'reconcile-form-twice') {
            $this->assertSame($this->finished[$attempt['of']], $write()->getAttribute('id'));
            $this->assertSame($before, $this->digestOfTheBank());

            return;
        }

        $this->assertSame($removals[$attempt['of']] ?? $attempt['of'], array_search($write()->getAttribute(isset($removals[$attempt['of']]) ? 'bank_match_id' : 'id'), $this->made, true));
        $this->assertSame($before, $this->digestOfTheBank());
    }

    /** Each deposit, its lines and its entry; each payment and void; every entry's lines; and undeposited funds on every day. */
    private function assertTheDepositsAreTheFixtures(): void
    {
        $number = static fn (?int $entry): ?string => $entry === null ? null : LedgerEntry::query()->findOrFail($entry)->number;
        $deposits = Deposit::query()->with(['account', 'lines.account'])->orderBy('id')->get();
        $this->assertSame(array_map(static fn (array $deposit): array => ['request_key' => self::key($deposit['request_key'])] + $deposit, $this->expected['deposits']), $deposits->map(fn (Deposit $deposit): array => [
            'request_key' => $deposit->request_key,
            'id' => $deposit->id, 'key' => array_search($deposit->id, $this->replayedDeposits, true), 'kind' => $deposit->kind, 'account' => $deposit->account?->code,
            'date' => Dates::plain((string) $deposit->deposit_date), 'amount' => $deposit->amount_minor, 'memo' => $deposit->memo, 'returned_payment_id' => $deposit->returned_payment_id,
            'entry' => $number($deposit->entry_id),
            'lines' => $deposit->lines->map(static fn (DepositLine $line): array => ['line_no' => $line->line_no, 'customer_payment_id' => $line->customer_payment_id, 'account' => $line->account?->code, 'amount' => $line->amount_minor, 'memo' => $line->memo])->all(),
        ])->all());

        foreach ($this->expected['expenses'] as $expense) {
            $row = Expense::query()->with('contact')->findOrFail($expense['id']);
            $this->assertSame([$expense['kind'], $expense['date'], $expense['vendor'], $expense['method'], $expense['reference'], $expense['memo'], $expense['amount'], $expense['entry'], self::key($expense['request_key'])], [
                $row->kind, Dates::plain((string) $row->expense_date), $row->contact?->name, $row->method, $row->reference, $row->memo, $row->amount_minor, $number($row->entry_id), $row->request_key,
            ], $expense['key']);
        }

        foreach ($this->expected['payments'] as $payment) {
            $row = CustomerPayment::query()->findOrFail($payment['id']);
            $void = DocumentVoid::query()->where('document_type', 'customer_payment')->where('document_id', $row->id)->first();
            $this->assertSame([$payment['amount'], $this->accountId($payment['account']), $payment['entry'], $payment['deposit'], $payment['void']], [
                $row->amount_minor, $row->account_id, $number($row->entry_id), DepositLine::query()->where('customer_payment_id', $row->id)->first()?->deposit_id,
                $void === null ? null : ['date' => Dates::plain((string) $void->void_date), 'entry' => $number($void->reversal_entry_id)],
            ], $payment['key']);
        }

        foreach ($this->expected['voids'] as $void) {
            $row = DocumentVoid::query()->findOrFail($void['id']);
            $this->assertSame([$void['document_type'], $void['date'], $void['reason'], $void['reversal_entry']], [$row->document_type, Dates::plain((string) $row->void_date), $row->reason, $number($row->reversal_entry_id)], $void['key']);
        }

        foreach ($this->expected['entries'] as $entry) {
            $row = LedgerEntry::query()->findOrFail($entry['id']);
            $this->assertSame([$entry['number'], $entry['kind'], $entry['date'], array_values($entry['source']), $entry['memo']], [$row->number, $row->kind, Dates::plain((string) $row->entry_date), [$row->source_type, $row->source_id, $row->source_event], $row->memo], $entry['number']);
            $this->assertSame(array_map(static fn (array $line): array => [$line['account'], $line['debit'] - $line['credit'], $line['memo']], $entry['lines']), array_map(static fn (array $line): array => [$line[0], $line[1], $line[3]], $this->postedLines($row->id)), $entry['number']);
        }

        $funds = app(UndepositedFunds::class);

        foreach ($this->expected['undeposited_funds_by_day'] as $date => $balance) {
            $on = $funds->on($date);
            $this->assertSame([$balance, $balance, []], [$on['balance']->minor(), $on['waiting']->minor(), $on['other']], "undeposited funds on {$date}");
        }

        $this->assertSame([], $funds->waiting());
    }

    private function assertTheMatchesAreTheFixtures(): void
    {
        $matches = BankMatch::query()->with(['account', 'lines', 'removal'])->orderBy('id')->get()->map(function (BankMatch $match): array {
            $sum = static fn (bool $bank): int => (int) $match->lines->filter(static fn ($line): bool => ($line->bank_line_id !== null) === $bank)->sum('amount_minor');

            return [
                'id' => $match->id, 'key' => array_search($match->id, $this->made, true), 'account' => $match->account->code,
                'bank_lines' => $match->lines->pluck('bank_line_id')->filter()->values()->all(),
                'money_lines' => $match->lines->pluck('ledger_line_id')->filter()->values()->map($this->nameOf(...))->all(),
                'start_items' => $match->lines->pluck('start_item_id')->filter()->values()->all(),
                'bank_side' => $sum(true), 'books_side' => $sum(false),
                'done_on' => $match->matched_at->format('Y-m-d'),
                'made' => $match->made, 'rule' => $match->rule_id === null ? null : array_search($match->rule_id, $this->rules, true), 'document' => $match->document_type === null ? null : ['type' => $match->document_type, 'id' => $match->document_id], 'request_key' => $match->request_key,
                'taken_off' => $match->removal === null ? null : ['id' => $match->removal->id, 'reason' => $match->removal->reason, 'on' => $match->removal->removed_at->format('Y-m-d')],
            ];
        })->all();

        $this->assertCount(20, $matches);
        $this->assertEquals(array_map(static fn (array $match): array => ['request_key' => self::key($match['request_key'])] + $match, $this->expected['matches']), $matches);
    }

    /** A form's key as the tests make it from the event's, or the bank line's own (T12), which the fixture writes whole. */
    private static function key(string $fixtures): string
    {
        return preg_match('/\A[0-9a-f]{32}\z/', $fixtures) === 1 ? $fixtures : md5($fixtures);
    }
}
