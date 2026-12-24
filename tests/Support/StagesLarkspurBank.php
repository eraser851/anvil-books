<?php

namespace Tests\Support;

use App\Banking\BankBalance;
use App\Banking\BankImports;
use App\Banking\BankMatches;
use App\Banking\BankRecordings;
use App\Banking\BankRules;
use App\Banking\Deposits;
use App\Banking\ImportTicks;
use App\Banking\ReadStatement;
use App\Banking\Reconciliations;
use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Expenses\Expenses;
use App\Invoicing\CustomerPayments;
use App\Models\BankLine;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\LedgerLine;
use App\Models\Reconciliation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The bank fixture's story in stages, for the browser test's bank pages
 * (tests/browser/helper.php replay-bank): each stage goes on from the one
 * before it, in a process of its own, so what the events made is kept beside
 * the test's database between them. The story itself is proved by
 * BankMatchesFixtureTest; here it only fills the pages, so what a rule would
 * record is recorded from its line, with the same amounts and accounts.
 */
trait StagesLarkspurBank
{
    use ReplaysLarkspurBank;

    /** The last event of each stage; the first stage is the books before Bank. */
    private const STAGES = ['none' => null, 'imported' => 'import-checking-b', 'reconciled' => 'rec-savings-aug', 'typed' => 'rec-savings-aug', 'ruled' => 'rec-savings-aug', 'waiting' => 'rec-savings-aug'];

    /** @var array<string, int> */
    protected array $imports = [];

    /** @var array<string, int> */
    protected array $made = [];

    protected function stageOfTheBank(string $stage, string $keptIn): void
    {
        $this->readTheBankFixture();
        $names = array_keys(self::STAGES);
        $before = $names[array_search($stage, $names, true) - 1] ?? null;

        if ($before === null) {
            $this->replayLarkspurExpenses();
        } else {
            foreach (json_decode((string) file_get_contents($keptIn), true, 512, JSON_THROW_ON_ERROR) as $name => $value) {
                $this->{$name} = $value;
            }

            $this->actingAs(User::query()->findOrFail(1));
            $this->replayTheBank(self::STAGES[$before], self::STAGES[$stage]);
        }

        if ($stage === 'typed') {
            // After the statements: one line to match, which a file's line can look like.
            $this->travelTo('2027-09-01 12:00:00');
            app(BankImports::class)->type($this->accountId('1010'), [['date' => '2027-09-01', 'description' => 'NORTHGATE PARKING', 'check_number' => null, 'amount_minor' => -750]], new ImportTicks, md5('typed after'));
        }

        if ($stage === 'ruled') {
            $this->travelTo('2027-09-01 12:00:00');
            $this->whatWaitsAndWhatRulesSay();
        }

        if ($stage === 'waiting') {
            $this->travelTo('2027-09-01 12:00:00');
            $this->depositsAndStatementsLookedAtAgain();
        }

        $kept = array_filter(get_object_vars($this), is_array(...));
        unset($kept['bank'], $kept['expected']);
        file_put_contents($keptIn, json_encode($kept, JSON_THROW_ON_ERROR));
    }

    /** Lines of September 1 for each thing the To match page can show beside one, and three more rules. */
    private function whatWaitsAndWhatRulesSay(): void
    {
        $checking = $this->accountId('1010');
        $rules = app(BankRules::class);
        $rules->make(['account_id' => null, 'how' => 'starts_with', 'text' => 'ONLINE TRANSFER TO SAVINGS', 'direction' => 'out', 'amount_minor' => null, 'kind' => 'transfer', 'contact_id' => null, 'to_account_id' => $this->accountId('1020'), 'memo' => null]);
        $rules->make(['account_id' => $checking, 'how' => 'exactly', 'text' => 'KEYLINE PARTS REFUND', 'direction' => 'in', 'amount_minor' => 1840, 'kind' => 'vendor_refund', 'contact_id' => $this->customerIds['keyline'], 'to_account_id' => $this->accountId('5010'), 'memo' => 'Parts sent back']);

        foreach ([[6420, 'check', '1208'], [3115, 'other', null], [1200, 'other', null], [1200, 'other', null]] as $index => [$amount, $method, $number]) {
            app(Expenses::class)->record(['expense_date' => '2027-09-01', 'contact_id' => null, 'account_id' => $checking, 'amount_minor' => $amount, 'method' => $method, 'reference' => $number, 'memo' => null,
                'lines' => [['account_id' => $this->accountId('6050'), 'amount_minor' => $amount, 'memo' => null]]], md5("waits {$index}"));
        }

        app(CustomerPayments::class)->record(['contact_id' => $this->customerIds['westbrook'], 'payment_date' => '2027-09-01', 'amount_minor' => 4000, 'method' => 'check', 'reference' => '2290',
            'account_id' => $this->accountId('1050'), 'memo' => null, 'applications' => [], 'keep_credit' => true], md5('waits for a deposit'));

        $typed = static fn (array $lines): array => array_map(static fn (array $line): array => ['date' => '2027-09-01', 'description' => $line[0], 'check_number' => $line[2] ?? null, 'amount_minor' => $line[1]], $lines);
        app(BankImports::class)->type($checking, $typed([
            ['CHECK 1208', -6420, '1208'], ['HALVERTON OFFICE SUPPLY', -3115], ['QUARRY COPY SHOP', -1200], ['QUARRY COPY SHOP', -1200],
            ['NORTHGATE PARKING LOT 2', -900], ['ONLINE TRANSFER TO SAVINGS', -20000], ['KEYLINE PARTS REFUND', 1840],
            ['CARD 9900110022332216 SOMETHING ELSE', -300], ['BRANCH DEPOSIT', 4000], ['RETURNED CHECK 2274', -33000],
        ]), new ImportTicks, md5('typed to match'));
        // One for each of the browser test's workers, to record and take off again.
        app(BankImports::class)->type($this->accountId('1020'), $typed(array_map(static fn (int $n): array => ["SAVINGS FEE {$n}", -100 - $n], range(0, 7))), new ImportTicks, md5('typed for the workers'));
    }

    /**
     * What the deposits' and the statements' pages can say beside the story's own: a payment that has waited 20 days; a
     * deposit that can be voided, one that is void, and a payment of a deposit returned; checking undone, with a line that
     * is on no statement; savings undone, with a line of August's that the books have in September; the card with an entry recorded
     * since its report.
     */
    private function depositsAndStatementsLookedAtAgain(): void
    {
        [$checking, $savings, $card] = [$this->accountId('1010'), $this->accountId('1020'), $this->accountId('2010')];
        $received = fn (string $date, int $amount, string $number): CustomerPayment => app(CustomerPayments::class)->record(['contact_id' => $this->customerIds['westbrook'], 'payment_date' => $date, 'amount_minor' => $amount, 'method' => 'check', 'reference' => $number,
            'account_id' => $this->accountId('1050'), 'memo' => null, 'applications' => [], 'keep_credit' => true], md5("received {$number}"));
        $paidIn = static fn (CustomerPayment $payment, array $lines): Deposit => app(Deposits::class)->record(['deposit_date' => '2027-09-01', 'account_id' => $checking, 'payments' => [$payment->id], 'lines' => $lines, 'memo' => null], md5("paid in {$payment->id}"));
        $spent = fn (int $account, string $date, int $amount): Expense => app(Expenses::class)->record(['expense_date' => $date, 'contact_id' => null, 'account_id' => $account, 'amount_minor' => $amount, 'method' => 'other', 'reference' => null, 'memo' => 'Workshop sundries',
            'lines' => [['account_id' => $this->accountId('6050'), 'amount_minor' => $amount, 'memo' => null]]], md5("spent {$account} {$date}"));
        $undo = static fn (int $account) => app(Reconciliations::class)->undo(Reconciliation::query()->where('account_id', $account)->sole(), 'To look at August again.');

        $received('2027-08-12', 21856, '2291');
        $paidIn($received('2027-08-30', 5000, '2292'), [['account_id' => $this->accountId('6040'), 'amount_minor' => -300, 'memo' => 'Kept back by the bank']]);
        app(Deposits::class)->void($paidIn($received('2027-08-31', 6000, '2293'), []), '2027-09-01', 'The slip was for another day.', md5('void a deposit'));
        app(BankImports::class)->type($checking, [['date' => '2027-09-01', 'description' => 'RETURNED CHECK 7719', 'check_number' => null, 'amount_minor' => -35000]], new ImportTicks, md5('the bank took one back'));
        app(ReturnedPayments::class)->record(BankLine::query()->where('description', 'RETURNED CHECK 7719')->sole(), CustomerPayment::query()->findOrFail($this->replayedPayments['pay-hollis-aug']), 0);

        $undo($checking);
        app(BankImports::class)->type($checking, [['date' => '2027-08-20', 'description' => 'CREDIT ADJUSTMENT', 'check_number' => null, 'amount_minor' => 750]], new ImportTicks, md5('on no statement'));
        $undo($savings);
        $books = $spent($savings, '2027-09-01', 6420);
        $line = app(BankImports::class)->type($savings, [['date' => '2027-08-31', 'description' => 'KEYLINE PARTS SUPPLY', 'check_number' => null, 'amount_minor' => -6420]], new ImportTicks, md5('the last of August'))->import;
        app(BankMatches::class)->make(['account_id' => $savings, 'bank_lines' => [['id' => BankLine::query()->where('bank_import_id', $line?->id)->sole()->id, 'attempt' => 0]],
            'ledger_lines' => [LedgerLine::query()->where('entry_id', $books->entry_id)->where('account_id', $savings)->sole()->id], 'start_items' => []], md5('two dates apart'));
        $spent($card, '2027-08-30', 3115);
    }

    /** The events after one, up to and with another. */
    private function replayTheBank(?string $after, ?string $through): void
    {
        $drafts = [];
        $running = $after === null;

        foreach ($after === $through ? [] : $this->bank['events'] as $event) {
            if ($running) {
                $this->travelTo("{$event['done_on']} 12:00:00");
                isset($event['from_line']) ? $this->recordedFromItsLine($event) : match ($event['type']) {
                    'bank_start' => $this->startFromTheFixture($event),
                    'payment', 'invoice' => $this->replayEvent($event, $drafts),
                    'expense', 'vendor_refund' => $this->replayedExpenses[$event['key']] = $this->recordFromTheFixture($event['type'], $event, $event['key'])->id,
                    'transfer' => $this->replayedTransfers[$event['key']] = $this->transferFromTheFixture($event, $event['key'])->id,
                    'deposit' => $this->depositFromTheFixture($event),
                    'import' => $this->importedFile($event),
                    'typed_lines' => $this->imports[$event['key']] = (int) app(BankImports::class)->type($this->accountId($event['account']), $this->typed($event['lines']), new ImportTicks, md5($event['key']))->import?->id,
                    'import_removal' => app(BankImports::class)->takeOff($this->imports[$event['import']], $event['reason']),
                    'match' => $this->made[$event['key']] = app(BankMatches::class)->make($this->matchOf($event), md5($event['key']))->id,
                    'match_removal' => app(BankMatches::class)->takeOff($this->made[$event['match']], $event['reason']),
                    'reconcile' => app(Reconciliations::class)->finish(['account_id' => $this->accountId($event['account']), 'end_date' => $event['end_date'], 'closing_minor' => BankBalance::stored($event['closing']['amount'], $event['closing']['owed'])], md5($event['key'])),
                    'rule' => app(BankRules::class)->make([
                        'account_id' => $this->accountId($event['account']), 'how' => $event['how'], 'text' => $event['text'], 'direction' => $event['direction'], 'amount_minor' => $event['amount'],
                        'kind' => $event['kind'], 'contact_id' => $event['vendor'] === null ? null : $this->customerIds[$event['vendor']], 'to_account_id' => $this->accountId($event['to_account']), 'memo' => $event['memo'],
                    ]),
                };
            }

            $running = $running || $event['key'] === $after;

            if ($event['key'] === $through) {
                return;
            }
        }
    }

    /** @param array<string, mixed> $event */
    private function importedFile(array $event): void
    {
        $service = app(BankImports::class);
        $choices = $this->choices($event);
        $id = $service->offer($this->accountId($event['account']), $event['file'], (string) file_get_contents(base_path("tests/Support/LarkspurBank/files/{$event['file']}")))->id;

        if (in_array(ReadStatement::CONFIRM, $service->preview($id, $choices)->read->asks, true)) {
            $service->confirmAccount($id, $choices);
        }

        $this->imports[$event['key']] = (int) $service->import($id, $choices, new ImportTicks($event['unticked']), md5($event['key']))->import?->id;
    }

    /** @param array<string, mixed> $event */
    private function recordedFromItsLine(array $event): void
    {
        $line = $this->fixtureLine($event['from_line']);

        if ($event['type'] === 'returned_payment') {
            app(ReturnedPayments::class)->record($line, CustomerPayment::query()->findOrFail($this->replayedPayments[$event['payment']]), $event['attempt']);

            return;
        }

        $service = app(BankRecordings::class);
        $match = $service->record($line, RecordAs::from($event['type']), [
            'memo' => $event['memo'],
            'contact_id' => $event['vendor'] === null ? null : $this->customerIds[$event['vendor']],
            'lines' => array_map(fn (array $row): array => ['account_id' => $this->accountId($row['account']), 'amount_minor' => $row['amount'], 'memo' => $row['memo']], $event['lines']),
        ] + $service->startingForm($line, RecordAs::from($event['type'])), $event['attempt']);
        $this->replayedExpenses[$event['key']] = (int) $match->document_id;
    }

    /** @param array{import: string, line: int} $line */
    private function fixtureLine(array $line): BankLine
    {
        foreach ($this->expected['bank_lines'] as $row) {
            if ([$row['import'], $row['line']] === [$line['import'], $line['line']]) {
                return BankLine::query()->findOrFail($row['id']);
            }
        }

        throw new \LogicException('The fixture has no such line.');
    }

    /** @param array<string, mixed> $match @return array<string, mixed> */
    private function matchOf(array $match): array
    {
        $account = $this->accountId($match['account']);
        $numbers = array_column($this->expected['entries'], 'number', 'key');
        $money = static fn (int $entry): int => LedgerLine::query()->where('entry_id', $entry)->where('account_id', $account)->sole()->id;
        $entry = fn (string $key): int => isset($numbers[$key]) ? (int) DB::table('ledger_entries')->where('number', $numbers[$key])->value('id') : Expense::query()->findOrFail($this->replayedExpenses[$key])->entry_id;

        return [
            'account_id' => $account,
            'bank_lines' => array_map(fn (array $bank): array => ['id' => $this->fixtureLine($bank)->id, 'attempt' => $bank['attempt']], $match['bank_lines']),
            'ledger_lines' => array_map(static fn (string $key): int => $money($entry($key)), $match['money']),
            'start_items' => array_map(static fn (string $key): int => (int) DB::table('bank_start_items')->where('ledger_line_id', $money($entry($key)))->value('id'), $match['start_items']),
        ];
    }
}
