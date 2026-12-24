<?php

namespace Tests\Feature\Banking;

use App\Banking\BankRecordings;
use App\Banking\BankRules;
use App\Ledger\Sequences;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBankRules;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * The lock order of the bank rules, read from the queries each write sends: the
 * contact a form names, then the ledger, and nothing read before them; and what
 * decides about a rule when its suggestion is recorded is read with a lock.
 */
class BankRulesLockOrderTest extends TestCase
{
    use MakesBankRules;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    /** @param Closure(): mixed $write @return list<array{string, bool}> every table read in the write's transactions, and whether with a lock */
    private function reads(Closure $write): array
    {
        $reads = [];
        $locks = self::LOCKS;
        DB::listen(static function (QueryExecuted $query) use (&$reads, $locks): void {
            $sql = strtolower($query->sql);

            if ($query->connection->transactionLevel() > 0 && preg_match('/^select.*? from [`"](\w+)[`"]/s', $sql, $from) === 1) {
                $reads[] = [$from[1], preg_match($locks, $sql) === 1];
            }
        });

        try {
            $write();
        } finally {
            DB::getEventDispatcher()->forget(QueryExecuted::class);
        }

        return $reads;
    }

    public function test_each_write_of_a_rule_takes_the_contact_then_the_ledger_and_reads_nothing_before(): void
    {
        $service = app(BankRules::class);
        $vendor = $this->vendor()->id;
        $a = $this->makeRule(['text' => 'A'])->id;
        $b = $this->makeRule(['text' => 'B'])->id;
        $form = $this->ruleForm(['contact_id' => $vendor]);
        $this->showLocksInQueries();

        foreach ([
            'make' => [[$vendor], fn () => $service->make($form)],
            'make with no vendor' => [[], fn () => $service->make(['contact_id' => null, 'text' => 'C'] + $form)],
            'change' => [[$vendor], fn () => $service->change($a, ['contact_id' => $vendor])],
            'change of something else' => [[], fn () => $service->change($a, ['memo' => 'Else'])],
            'reorder' => [[], function () use ($service, $a): void {
                $now = $service->inOrder()->modelKeys();
                $service->reorder([...array_diff($now, [$a]), $a], $now);
            }],
            'remove' => [[], fn () => $service->remove($b)],
        ] as $what => [$contacts, $write]) {
            // Everything the write sends, in order, beside the locks it asks for.
            $first = [];
            DB::listen(static function (QueryExecuted $query) use (&$first): void {
                if ($query->connection->transactionLevel() > 0) {
                    $first[] = in_array(Sequences::JOURNAL, $query->bindings, true) ? 'ledger' : (preg_match('/ from [`"](\w+)[`"]/', strtolower($query->sql), $from) === 1 ? $from[1] : 'write');
                }
            });
            $this->assertTheContactsAreHeldBeforeTheLedger($what, $contacts, $write);
            $this->assertSame([...array_fill(0, count($contacts), 'contacts'), 'ledger'], array_slice($first, 0, count($contacts) + 1), $what);
        }
    }

    public function test_recording_what_a_rule_suggested_takes_the_expenses_locks_and_reads_the_rule_with_one(): void
    {
        $rule = $this->makeRule(['contact_id' => $this->vendor()->id]);
        [$line] = $this->bankLines([['2027-05-06', -4200, 'QUARRY PARKING']]);
        [$undone] = app(BankRecordings::class)->recordEach($this->byRules()->toRecord());
        $this->assertNotNull($undone->match);
        $this->takeOff($undone->match);
        $this->voidAny($this->documentOf($undone->match), '2027-05-06');
        $next = $this->makeRule(['contact_id' => $this->vendor()->id, 'text' => 'QUARRY']);
        $forms = $this->byRules()->toRecord();
        $this->assertSame([$line->id, $next->id], [$forms[0]['bank_line'], $forms[0]['rule']]);
        $this->showLocksInQueries();

        $reads = $this->reads(static fn (): array => app(BankRecordings::class)->recordEach($forms));
        $this->assertSame([['contacts', true], ['sequences', true]], array_slice($reads, 0, 2));

        foreach (['bank_rules', 'bank_matches', 'bank_match_lines', 'bank_match_removals'] as $table) {
            $this->assertContains([$table, true], $reads);
        }

        $this->assertNotContains(['bank_rules', false], $reads);
        $this->assertNotContains(['bank_matches', false], $reads);
        $this->assertNotContains(['bank_match_removals', false], $reads);
        $this->assertTrue($rule->exists);
    }
}
