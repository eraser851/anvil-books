<?php

namespace Tests\Support;

use App\Banking\BankBalance;
use App\Banking\BankImports;
use App\Banking\BankMatches;
use App\Banking\BankRecordings;
use App\Banking\ImportTicks;
use App\Banking\ReadStatement;
use App\Banking\Reconciliations;
use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Models\BankLine;
use App\Models\CustomerPayment;
use App\Models\Expense;
use App\Models\LedgerLine;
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
    private const STAGES = ['none' => null, 'imported' => 'import-checking-b', 'reconciled' => 'rec-savings-aug', 'typed' => 'rec-savings-aug'];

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

        $kept = array_filter(get_object_vars($this), is_array(...));
        unset($kept['bank'], $kept['expected']);
        file_put_contents($keptIn, json_encode($kept, JSON_THROW_ON_ERROR));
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
                    // No page shows a rule yet.
                    'rule' => null,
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
