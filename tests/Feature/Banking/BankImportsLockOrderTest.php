<?php

namespace Tests\Feature\Banking;

use App\Banking\BankImports;
use App\Banking\ImportChoices;
use App\Banking\ImportTicks;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ImportsBankFiles;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * The lock order of an import, of typed lines, of keeping an account's number
 * and of taking an import off, read from the queries each sends (as
 * BankStartsLockOrderTest does): the ledger first; then a plain read; and
 * nothing at all is locked after it.
 */
class BankImportsLockOrderTest extends TestCase
{
    use ImportsBankFiles;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->giveStart($this->startForm());
        $this->showLocksInQueries();
    }

    /** @param Closure(): mixed $write */
    private function assertOnlyTheLedgerIsLocked(string $then, Closure $write): void
    {
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = [strtolower($query->sql), $query->bindings, $query->connection->transactionLevel()];
        });

        $write();
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        [$sql, $bindings] = $queries[0];
        $this->assertMatchesRegularExpression('/^select \* from [`"]sequences[`"].*for update/s', $sql, 'the ledger first');
        $this->assertContains('journal', $bindings);
        $this->assertMatchesRegularExpression('/^select \* from [`"]'.$then.'[`"]/', $queries[1][0]);

        foreach (array_slice($queries, 1) as [$sql, , $level]) {
            $this->assertSame(1, $level, 'all in one transaction');
            $this->assertDoesNotMatchRegularExpression(self::LOCKS, $sql, 'nothing is locked after the ledger');
        }
    }

    public function test_the_ledger_is_the_only_lock(): void
    {
        $service = app(BankImports::class);
        $this->importFile('1010', $this->csvFile([['2027-05-03', -100, 'FEE']]));
        $file = $this->ofxFile($this->ofxStatement([['2027-05-06', -100, 'FEE', 'A1'], ['2027-05-03', -100, 'OTHER', 'A2']]));
        $id = $service->offer($this->accountId('1010'), 'a.ofx', $file)->id;
        $import = null;
        $checking = $this->accountId('1010');
        $columns = $this->columns();

        $this->assertOnlyTheLedgerIsLocked('ledger_accounts', static fn () => $service->confirmAccount($id));
        $this->assertOnlyTheLedgerIsLocked('ledger_accounts', static fn () => $service->forgetFileAccount($checking));
        $service->confirmAccount($id);
        $this->assertOnlyTheLedgerIsLocked('bank_imports', static function () use ($service, $id, &$import): void {
            $import = $service->import($id, new ImportChoices, new ImportTicks(ticked: [2]), md5('a'))->import;
        });
        $this->assertSame(2, $import?->new_count);
        $this->assertOnlyTheLedgerIsLocked('bank_imports', static fn () => $service->import($id, new ImportChoices, new ImportTicks, md5('a')));
        $this->assertOnlyTheLedgerIsLocked('bank_imports', static fn () => $service->type($checking, [['date' => '2027-05-07', 'description' => 'FEE', 'amount_minor' => -100]], new ImportTicks, md5('b')));
        $this->assertOnlyTheLedgerIsLocked('bank_imports', static fn () => $service->takeOff((int) $import?->id, 'Wrong'));
        $this->assertOnlyTheLedgerIsLocked('bank_imports', static fn () => $service->takeOff((int) $import?->id, 'Wrong'));

        $id = $service->offer($this->accountId('1010'), 'b.csv', $this->csvFile([['2027-05-08', -100, 'FEE']]))->id;
        $this->assertOnlyTheLedgerIsLocked('bank_imports', static fn () => $service->import($id, new ImportChoices(columns: $columns), new ImportTicks, md5('c')));
    }

    public function test_offering_and_looking_lock_nothing_and_write_nothing(): void
    {
        $service = app(BankImports::class);
        $file = $this->csvFile([['2027-05-03', -100, 'FEE']]);
        $before = $this->digestOfTheBank();
        $this->assertSame([], $this->locksOf(function () use ($service, $file): void {
            $id = $service->offer($this->accountId('1010'), 'a.csv', $file)->id;
            $service->preview($id);
            $service->preview($id, new ImportChoices(columns: $this->columns()));
            $service->cancel($id);
            $service->previewTyped($this->accountId('1010'), [['date' => '2027-05-07', 'description' => 'FEE', 'amount_minor' => -100]]);
        }));
        $this->assertSame($before, $this->digestOfTheBank());
    }
}
