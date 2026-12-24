<?php

namespace Tests\Feature\Banking;

use App\Banking\BankImports;
use App\Banking\BankMatches;
use App\Banking\BankSuggestions;
use App\Banking\Deposits;
use App\Banking\ImportTicks;
use App\Banking\ReadStatement;
use App\Banking\UndepositedFunds;
use App\Invoicing\DocumentVoids;
use App\Ledger\Dates;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\DepositLine;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesDeposits;
use Tests\Support\ReplaysLarkspurBank;
use Tests\TestCase;

/**
 * The bank fixture's matches (tests/Support/LarkspurBank) made through the
 * service in its order, on the three earlier fixtures replayed and its own
 * documents recorded, compared with expected.json row by row; each attempt
 * about a match at its place; and what is suggested once each file is in.
 *
 * Its payments into undeposited funds and its deposits are recorded through
 * their own services, and every deposit, payment, void and entry of the
 * fixture's is compared with the rows.
 *
 * What later pieces make is stood in for, and only as far as a match asks. For
 * order step 10: a document recorded from a line is recorded, and then matched
 * as a person would; and a payment returned after its deposit is voided with
 * no registered rule asked, its return's rows written straight in (MakesDeposits). For step 12: a
 * finished statement is its row.
 */
class BankMatchesFixtureTest extends TestCase
{
    use MakesDeposits;
    use ReplaysLarkspurBank;
    use RunsOnEngines;

    private const RETURNED = 'The bank returned this payment.';

    /** @var array<string, int> import event key => bank_imports id */
    private array $imports = [];

    /** @var array<string, int> the event that made a match => bank_matches id */
    private array $made = [];

    /** @var array<string, array<string, mixed>> the event that made a match => its form */
    private array $forms = [];

    /** @var list<string> */
    private array $tried = [];

    public function test_the_fixtures_matches_attempts_and_suggestions(): void
    {
        $this->readTheBankFixture();
        $this->replayLarkspurExpenses();
        $drafts = [];

        foreach ($this->bank['events'] as $event) {
            $this->travelTo("{$event['done_on']} 12:00:00");
            match ($event['type']) {
                'bank_start' => $this->startFromTheFixture($event),
                'payment', 'invoice' => $this->replayEvent($event, $drafts),
                'expense', 'vendor_refund' => $this->replayedExpenses[$event['key']] = $this->recordFromTheFixture($event['type'], $event, $event['key'])->id,
                'transfer' => $this->replayedTransfers[$event['key']] = $this->transferFromTheFixture($event, $event['key'])->id,
                'deposit' => $this->depositFromTheFixture($event),
                'returned_payment' => $this->returned($event),
                'import' => $this->import($event),
                'typed_lines' => $this->imports[$event['key']] = (int) app(BankImports::class)->type($this->accountId($event['account']), $this->typed($event['lines']), new ImportTicks, md5($event['key']))->import?->id,
                'import_removal' => app(BankImports::class)->takeOff($this->imports[$event['import']], $event['reason']),
                'match' => $this->matched($event['key'], $this->formOf($event)),
                'match_removal' => app(BankMatches::class)->takeOff($this->made[$event['match']], $event['reason']),
                'reconcile' => $this->statementRow($event['account'], $event['end_date']),
                'rule' => null,
            };

            if (isset($event['from_line'])) {
                $expected = array_column($this->expected['matches'], null, 'key')[$event['key']];
                $this->matched($event['key'], $this->formOf(['account' => $expected['account'], 'bank_lines' => [$event['from_line'] + ['attempt' => $event['attempt']]], 'numbers' => $expected['money_lines'], 'start_items' => []]));
            }

            $this->suggestionsAfter($event['key']);

            foreach ($this->bank['not_posted'] as $attempt) {
                if ($attempt['after'] === $event['key']) {
                    $this->travelTo("{$attempt['attempted_on']} 12:00:00");
                    $this->attempt($attempt);
                }
            }
        }

        $this->assertTheMatchesAreTheFixtures();
        $this->assertTheDepositsAreTheFixtures();
        $this->assertSame([
            'deposit-form-twice', 'void-hollis-in-deposit', 'money-line-twice', 'bank-line-twice', 'match-removal-twice', 'match-form-of-an-earlier-attempt', 'start-item-by-its-line', 'settled-line-in-a-match', 'match-form-twice',
            'take-off-import-with-match', 'take-off-match-reconciled', 'match-across-accounts', 'match-a-cent-off', 'void-deposit-under-a-return',
        ], $this->tried);
        $this->assertSame(['1010' => [], '1020' => [], '2010' => []], array_map(fn (int $account): array => app(BankSuggestions::class)->read($account)->lines, ['1010' => $this->accountId('1010'), '1020' => $this->accountId('1020'), '2010' => $this->accountId('2010')]), 'nothing is left to match');

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('PASS: 3 bank starts checked', $output);
        $this->assertStringContainsString('PASS: 6 bank imports checked', $output);
        $this->assertStringContainsString('PASS: 19 bank matches checked; the two sides of each are equal to the cent, on one account, and no line is in two.', $output);
        $this->assertStringContainsString('PASS: 2 deposits and 1 returned payment checked;', $output);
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

    /** The payment voided on the bank's date and, when it went through a deposit, the return's rows: order step 10's to write. @param array<string, mixed> $event */
    private function returned(array $event): void
    {
        $line = $this->bankLine($event['from_line']);

        $payment = CustomerPayment::query()->findOrFail($this->replayedPayments[$event['payment']]);
        $date = Dates::plain($line->line_date);

        if (array_column($this->expected['payments'], 'deposit', 'key')[$event['payment']] === null) {
            app(DocumentVoids::class)->voidPayment($payment, $date, self::RETURNED, md5($event['key']));
        } else {
            $this->voidPastItsDeposit($payment, $date, self::RETURNED, md5($event['key']));
            $memo = array_column($this->expected['entries'], 'memo', 'key')["{$event['key']}/return"];
            $this->replayedDeposits[$event['key']] = $this->returnRow($payment, $date, memo: $memo)->id;
        }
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
        $service = app(BankMatches::class);
        $write = match (true) {
            $attempt['action'] === 'match' => fn () => $this->makeMatch($this->formOf($attempt['match']), $attempt['key']),
            $attempt['action'] === 'match_removal' => fn () => $service->takeOff($this->made[$attempt['match_removal']['match']], $attempt['match_removal']['reason']),
            $attempt['key'] === 'take-off-import-with-match' => fn () => app(BankImports::class)->takeOff($this->imports[$attempt['import_removal']['import']], $attempt['import_removal']['reason']),
            $attempt['action'] === 'repeat' && isset($removals[$attempt['of']]) => fn () => $service->takeOff($this->made[$removals[$attempt['of']]]),
            $attempt['action'] === 'repeat' && str_starts_with($attempt['of'], 'match-') => fn () => $this->makeMatch($this->forms[$attempt['of']], $attempt['of']),
            $attempt['key'] === 'deposit-form-twice' => fn () => $this->depositFromTheFixture(array_column($this->bank['events'], null, 'key')[$attempt['of']]),
            $attempt['key'] === 'void-hollis-in-deposit' => fn () => app(DocumentVoids::class)->voidPayment($this->replayedPayments[$attempt['document']], $attempt['date'], $attempt['reason'], md5($attempt['key'])),
            $attempt['key'] === 'void-deposit-under-a-return' => fn () => app(Deposits::class)->void($this->replayedDeposits[$attempt['document']], $attempt['date'], $attempt['reason'], md5($attempt['key'])),
            default => null,
        };

        if ($write === null) {
            return;
        }

        $this->tried[] = $attempt['key'];

        if ($attempt['outcome'] === 'refused') {
            // An entry on a finished statement is order step 10's reason to refuse a void; it is the second of two here.
            $this->assertChangesNothing(array_values(array_diff($attempt['refused_because'], ['entry_reconciled'])), $write);

            return;
        }

        $before = $this->digestOfTheBank();

        if ($attempt['key'] === 'deposit-form-twice') {
            $this->assertSame($this->replayedDeposits[$attempt['of']], $write()->getAttribute('id'));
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
        // The return's own request key is written with it, by order step 10.
        $this->assertSame(array_map(static fn (array $deposit): array => array_diff_key($deposit, ['request_key' => 0]), $this->expected['deposits']), $deposits->map(fn (Deposit $deposit): array => [
            'id' => $deposit->id, 'key' => array_search($deposit->id, $this->replayedDeposits, true), 'kind' => $deposit->kind, 'account' => $deposit->account?->code,
            'date' => Dates::plain((string) $deposit->deposit_date), 'amount' => $deposit->amount_minor, 'memo' => $deposit->memo, 'returned_payment_id' => $deposit->returned_payment_id,
            'entry' => $number($deposit->entry_id),
            'lines' => $deposit->lines->map(static fn (DepositLine $line): array => ['line_no' => $line->line_no, 'customer_payment_id' => $line->customer_payment_id, 'account' => $line->account?->code, 'amount' => $line->amount_minor, 'memo' => $line->memo])->all(),
        ])->all());

        foreach ($this->expected['deposits'] as $deposit) {
            if ($deposit['kind'] === 'deposit') {
                $this->assertSame(md5($deposit['request_key']), Deposit::query()->findOrFail($deposit['id'])->request_key);
            }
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
                'taken_off' => $match->removal === null ? null : ['id' => $match->removal->id, 'reason' => $match->removal->reason, 'on' => $match->removal->removed_at->format('Y-m-d')],
            ];
        })->all();

        $this->assertCount(20, $matches);
        // How a match was made, its rule, its document and that key are recording from a line's to write.
        $this->assertSame(array_map(static fn (array $match): array => array_diff_key($match, ['made' => 0, 'rule' => 0, 'document' => 0, 'request_key' => 0]), $this->expected['matches']), $matches);

        foreach ($this->expected['matches'] as $match) {
            if ($match['made'] === 'matched') {
                $this->assertSame(['matched', null, null, md5($match['request_key'])], array_values(BankMatch::query()->findOrFail($match['id'])->only(['made', 'rule_id', 'document_id', 'request_key'])));
            }
        }
    }
}
