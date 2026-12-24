<?php

namespace Tests\Feature\Banking;

use App\Banking\BankCheck;
use App\Banking\BankRecordings;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBankRules;
use Tests\TestCase;

/** The rules' part of anvil:ledger:check: a match that names a rule it may not, and a rule nobody could have made, written straight into the tables. */
class BankRulesCheckTest extends TestCase
{
    use MakesBankRules;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    /** @return array<string, array{array<string, mixed>, list<string>}> a rule's row beside one that holds, and what is said of it */
    public static function wrongRules(): array
    {
        $cannot = 'Bank rule 2 is not one that can be made. ';

        return [
            'no words' => [['text' => ' '], [$cannot.'Give the words']],
            'no way of fitting' => [['how' => 'ends_with'], [$cannot.'Say how the words fit']],
            'no way of the money' => [['direction' => 'up'], [$cannot.'Say which way the money goes']],
            'an amount below zero' => [['amount_minor' => -1], [$cannot.'The exact amount is above $0.00']],
            'a kind there is not' => [['kind' => 'deposit'], [$cannot.'Choose what the rule suggests']],
            'an expense of money in' => [['direction' => 'in'], [$cannot.'An expense is money out.']],
            'a refund from nobody' => [['kind' => 'vendor_refund', 'direction' => 'in'], [$cannot.'Choose the vendor']],
            'no account to go to' => [['to_account_id' => null], [$cannot.'Choose the account it goes to.']],
            'wrong and removed' => [['to_account_id' => null, 'retired_at' => '2027-05-10 12:00:00'], [$cannot.'Choose the account it goes to.']],
            'a place taken' => [['sort_order' => 1], ['Bank rules 1 and 2 have the same place in the order.']],
            'the same said twice' => [['text' => 'quarry  parking'], ['Bank rules 1 and 2 say the same.']],
            'a place of one removed' => [['sort_order' => 1, 'retired_at' => '2027-05-10 12:00:00'], []],
        ];
    }

    /** @param array<string, mixed> $row @param list<string> $says */
    #[DataProvider('wrongRules')]
    public function test_a_rule_written_past_the_service_is_found(array $row, array $says): void
    {
        $this->makeRule();
        DB::table('bank_rules')->insert($row + ['sort_order' => 2, 'text' => 'OTHER'] + $this->ruleForm());
        $faults = app(BankCheck::class)->run();
        $this->assertSame($says === [] ? [] : [BankCheck::RULE], array_values(array_unique(array_column($faults, 'code'))));
        $this->assertCount(count($says), $faults);

        foreach ($says as $at => $sentence) {
            $this->assertStringStartsWith($sentence, $faults[$at]->sentence);
        }

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame($says === [] ? 0 : 1, $exit, $output);
    }

    /** @return array<string, array{Closure(self, int): void, list<string>}> */
    public static function wrongMatches(): array
    {
        return [
            'a rule that is not there' => [static function (self $test, int $expense): void {
                Schema::disableForeignKeyConstraints();
                $test->write($expense, ['rule_id' => 99]);
                Schema::enableForeignKeyConstraints();
            }, ['Bank match 2 names bank rule 99, which is not there.']],
            'matched by hand' => [static fn (self $test, int $expense) => $test->write($expense, ['made' => 'matched', 'document_type' => null, 'document_id' => null]),
                ['Bank match 2 names a bank rule, but nothing was recorded with it. A rule only suggests what to record.']],
            'one line by one rule again' => [static fn (self $test, int $expense) => $test->write($expense),
                ['Bank line 1 was recorded by bank rule 1 more than once. What was undone is not suggested again.']],
        ];
    }

    /** @param array<string, mixed> $match */
    public function write(int $expense, array $match = []): void
    {
        $id = DB::table('bank_matches')->insertGetId($match + [
            'account_id' => $this->accountId('1010'), 'made' => 'recorded', 'document_type' => 'expense', 'document_id' => $expense, 'rule_id' => 1, 'request_key' => bin2hex(random_bytes(16)), 'matched_at' => '2027-05-10 12:00:00', 'matched_by' => 1,
        ]);
        $money = $this->lineOn((int) DB::table('expenses')->where('id', $expense)->value('entry_id'))->id;

        foreach ([['bank_line_id' => 1, 'ledger_line_id' => null], ['bank_line_id' => null, 'ledger_line_id' => $money]] as $line) {
            DB::table('bank_match_lines')->insert($line + ['bank_match_id' => $id, 'amount_minor' => -750]);
        }
    }

    /**
     * @param  Closure(self, int): void  $write
     * @param  list<string>  $says
     */
    #[DataProvider('wrongMatches')]
    public function test_a_match_that_names_a_rule_it_may_not_is_found(Closure $write, array $says): void
    {
        $this->makeRule();
        $this->bankLines([['2027-05-06', -750, 'QUARRY PARKING']]);
        [$first] = app(BankRecordings::class)->recordEach($this->byRules()->toRecord());
        $this->assertNotNull($first->match);
        $this->takeOff($first->match);
        $this->assertSame([], app(BankCheck::class)->run());

        $write($this, (int) $first->match->document_id);
        $faults = array_values(array_filter(app(BankCheck::class)->run(), static fn ($fault): bool => $fault->code === BankCheck::MATCH_RULE));
        $this->assertSame($says, array_values(array_intersect(array_column($faults, 'sentence'), $says)), implode("\n", array_column($faults, 'sentence')));
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FAULT (bank_match_rule): ', $output);
    }
}
