<?php

namespace Tests\Support;

use Anvil\Platform\Statements\Csv\CsvAnswers;
use Anvil\Platform\Statements\Csv\DateFormat;
use App\Banking\BankBalance;
use App\Banking\BankStarts;
use App\Banking\Deposits;
use App\Banking\ImportChoices;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\LedgerLine;

/**
 * The bank fixture (tests/Support/LarkspurBank) read, and what its tests need
 * of it in common: its bank starts given and its deposits recorded through the
 * services, and its answers about a file and its typed lines as the services
 * take them.
 */
trait ReplaysLarkspurBank
{
    use ReplaysLarkspurExpenses;

    /** @var array<string, mixed> */
    protected array $bank;

    /** @var array<string, mixed> */
    protected array $expected;

    /** @var array<string, int> deposit event key => deposits id */
    protected array $replayedDeposits = [];

    protected function readTheBankFixture(): void
    {
        foreach (['bank', 'expected'] as $file) {
            $this->{$file} = json_decode((string) file_get_contents(base_path("tests/Support/LarkspurBank/{$file}.json")), true, 512, JSON_THROW_ON_ERROR);
        }
    }

    /** @param array<string, mixed> $event */
    protected function startFromTheFixture(array $event): void
    {
        app(BankStarts::class)->give([
            'account_id' => $this->accountId($event['account']),
            'start_date' => $event['start_date'],
            'bank_minor' => BankBalance::stored($event['balance']['amount'], $event['balance']['owed']),
            'outstanding' => array_map(fn (string $key): int => LedgerLine::query()
                ->where('entry_id', Expense::query()->findOrFail($this->replayedExpenses[$key])->entry_id)
                ->where('account_id', $this->accountId($event['account']))->sole()->id, $event['outstanding']),
        ], md5($event['key']));
    }

    /**
     * A deposit of the fixture's, its payments named by the events that received them (ReplaysLarkspurInvoicing).
     *
     * @param  array<string, mixed>  $event
     */
    protected function depositFromTheFixture(array $event): Deposit
    {
        $deposit = app(Deposits::class)->record([
            'deposit_date' => $event['date'],
            'account_id' => $this->accountId($event['account']),
            'payments' => array_map(fn (string $key): int => $this->replayedPayments[$key], $event['payments']),
            'lines' => array_map(fn (array $line): array => ['account_id' => $this->accountId($line['account']), 'amount_minor' => $line['amount'], 'memo' => $line['memo']], $event['lines']),
            'memo' => $event['memo'],
        ], md5($event['key']));
        $this->replayedDeposits[$event['key']] ??= $deposit->id;

        return $deposit;
    }

    /** @param array<string, mixed> $form */
    protected function choices(array $form): ImportChoices
    {
        return new ImportChoices(columns: $this->answers($form), signsTurned: $form['signs_reversed'] ?? null);
    }

    /** @param array<string, mixed> $form */
    protected function answers(array $form): ?CsvAnswers
    {
        if (($form['answers'] ?? null) === null) {
            return null;
        }

        $answers = $this->bank['setup']['csv_answers'][$form['answers']];

        return $this->answersOf($answers, array_values(array_filter([$answers['date'], $answers['description'], $answers['check_number'], $answers['amount'], $answers['money_out'], $answers['money_in'], $answers['balance']])));
    }

    /**
     * @param  array<string, string|null>  $a
     * @param  list<string>  $headings
     */
    protected function answersOf(array $a, array $headings): CsvAnswers
    {
        return new CsvAnswers(
            $headings, true, $a['date'], $a['date_order'] === 'month_first' ? DateFormat::MonthDayYear : DateFormat::DayMonthYear,
            $a['description'], $a['amount'], $a['money_out'], $a['money_in'], '.', checkNumber: $a['check_number'], balance: $a['balance'],
        );
    }

    /** @param list<array<string, mixed>> $lines @return list<array<string, mixed>> */
    protected function typed(array $lines): array
    {
        return array_map(static fn (array $line): array => ['amount_minor' => $line['amount']] + $line, $lines);
    }
}
