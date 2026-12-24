<?php

namespace Tests\Feature\Banking;

use App\Banking\BankCheck;
use App\Banking\UndepositedFunds;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\CustomerPayment;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesDeposits;
use Tests\TestCase;

/**
 * What waits in undeposited funds (App\Banking\UndepositedFunds): the payments,
 * oldest first, with their days; those that have waited long enough for a word
 * on Home; and the account on any date, whose balance is what waited then and
 * the other entries, named.
 */
class UndepositedFundsTest extends TestCase
{
    use MakesDeposits;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
    }

    /** @return list<array{int, int}> payment id, days */
    private function waiting(bool $long = false): array
    {
        $funds = app(UndepositedFunds::class);

        return array_map(static fn (array $row): array => [$row['payment']->id, $row['days']], $long ? $funds->waitingLong() : $funds->waiting());
    }

    /** @return array{string, string, list<array{string, string}>} balance, waiting, the others' dates and amounts */
    private function on(string $date): array
    {
        $on = app(UndepositedFunds::class)->on($date);

        return [$on['balance']->format(), $on['waiting']->format(), array_map(static fn (array $line): array => [$line['date'], $line['amount']->format()], $on['other'])];
    }

    public function test_payments_wait_oldest_first_with_their_days(): void
    {
        $this->assertSame([], $this->waiting());
        [$new, $old, $sameDay, $ahead] = [$this->payment(100, '2027-05-10'), $this->payment(200, '2027-04-25'), $this->payment(300, '2027-04-25'), $this->payment(400, '2027-05-12')];
        $this->payment(500, '2027-04-01', '1010');
        $this->assertSame([[$old->id, 15], [$sameDay->id, 15], [$new->id, 0], [$ahead->id, 0]], $this->waiting());
        $this->assertSame('Westbrook Community Choir', app(UndepositedFunds::class)->waiting()[0]['customer']);

        // Home speaks after 14 days: on the fifteenth, not on the fourteenth.
        $this->assertSame([[$old->id, 15], [$sameDay->id, 15]], $this->waiting(long: true));
        $this->travelTo('2027-05-09 12:00:00');
        $this->assertSame([], $this->waiting(long: true));
        $this->travelTo('2027-05-10 12:00:00');

        $deposit = $this->deposit($this->depositForm([$old, $new], [], ['deposit_date' => '2027-05-10']));
        $this->voidPayment($sameDay);
        $this->assertSame([[$ahead->id, 0]], $this->waiting());
        $this->voidDeposit($deposit);
        $this->assertSame([[$old->id, 15], [$new->id, 0], [$ahead->id, 0]], $this->waiting());
    }

    public function test_the_account_on_a_date_is_what_waited_then_and_the_other_entries_named(): void
    {
        $this->assertSame(['$0.00', '$0.00', []], $this->on('2027-05-10'));
        [$one, $two] = [$this->payment(35000, '2027-05-03'), $this->payment(19856, '2027-05-04')];
        $deposit = $this->deposit($this->depositForm([$one, $two]));
        $this->assertSame([['$0.00', '$0.00', []], ['$350.00', '$350.00', []], ['$548.56', '$548.56', []], ['$0.00', '$0.00', []]], array_map($this->on(...), ['2027-05-02', '2027-05-03', '2027-05-04', '2027-05-05']), 'everything paid in: nothing is left');

        // The deposit void, one paid in again and returned by the bank, the other voided.
        $this->voidDeposit($deposit, '2027-05-06');
        $this->deposit($this->depositForm([$one], [], ['deposit_date' => '2027-05-07']));
        $this->voidPayment($two, '2027-05-08');
        $this->voidPastItsDeposit($one, '2027-05-09', 'Returned', md5('returned'));
        $this->returnRow($one, '2027-05-09');
        $this->assertSame([['$548.56', '$548.56', []], ['$198.56', '$198.56', []], ['$0.00', '$0.00', []], ['$0.00', '$0.00', []]], array_map($this->on(...), ['2027-05-06', '2027-05-07', '2027-05-08', '2027-05-09']));

        // A journal entry on the account is no payment: it is named beside them.
        $entry = $this->moneyLine('2027-05-06', 1500, '1050');
        $this->payment(100, '2027-05-10');
        $this->assertSame(['$16.00', '$1.00', [['2027-05-06', '$15.00']]], $this->on('2027-05-10'));
        $this->assertSame([$entry->entry_id, 'For the bank start tests'], array_values(array_intersect_key(app(UndepositedFunds::class)->on('2027-05-10')['other'][0], ['entry_id' => 0, 'memo' => 0])));
        $this->assertTheBooksHold();
    }

    public function test_reading_costs_the_same_whatever_waits_and_nothing_is_locked_or_written(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(UndepositedFunds::class)->waiting();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->payment();
        $few = $count();

        for ($i = 0; $i < 12; $i++) {
            $this->payment(100 + $i);
        }

        $before = $this->digestOfTheBank();
        $this->assertSame($few, $count());
        $this->assertLessThanOrEqual(4, $few);
        $this->assertSame($before, $this->digestOfTheBank());
    }

    public function test_with_no_such_account_nothing_waits_and_no_payment_is_received_into_it(): void
    {
        $chart = app(ChartOfAccounts::class);
        $chart->change($chart->create(['code' => '1056', 'name' => 'Till', 'type' => 'asset', 'subtype' => 'bank']), ['role' => 'undeposited_funds']);
        $this->assertNull(app(UndepositedFunds::class)->account(), 'a bank account with the role is not a place to wait');

        try {
            $this->payment();
            $this->fail('1050 no longer has the role.');
        } catch (Refused) {
            $this->assertSame(0, CustomerPayment::query()->count());
        }

        $this->assertSame([[], ['$0.00', '$0.00', []]], [$this->waiting(), $this->on('2027-05-10')]);
    }

    public function test_while_payments_wait_the_role_stays_and_its_account_stays_no_bank_account(): void
    {
        $chart = app(ChartOfAccounts::class);
        $funds = $this->accountId('1050');
        $till = $chart->create(['code' => '1056', 'name' => 'Till', 'type' => 'asset', 'subtype' => 'other_current_asset']);
        $one = $this->payment(100, '2027-05-03');
        $two = $this->payment(200, '2027-05-04');
        $before = $this->digestOfTheBank();
        $accounts = DB::table('ledger_accounts')->orderBy('id')->get()->toJson();

        $refused = function (callable $act): array {
            try {
                $act();
            } catch (Refused $refused) {
                return [array_column($refused->refusals(), 'reason'), $refused->refusals()[0]->sentence];
            }

            $this->fail('The chart should have refused.');
        };

        $name = LedgerAccount::query()->findOrFail($funds)->name;
        $this->assertSame(
            [[Reasons::PAYMENTS_WAIT_IN_ACCOUNT], "2 customers' payments are waiting in 1050 {$name}, so the role stays with it. Deposit them, or void them, first."],
            $refused(fn () => $chart->change($till->id, ['role' => 'undeposited_funds'])),
        );
        $this->assertSame([Reasons::PAYMENTS_WAIT_IN_ACCOUNT], $refused(fn () => $chart->create(['code' => '1057', 'name' => 'Drawer', 'type' => 'asset', 'subtype' => 'other_current_asset', 'role' => 'undeposited_funds']))[0]);
        $this->assertSame(
            [[Reasons::PAYMENTS_WAIT_IN_ACCOUNT], "2 customers' payments are waiting in 1050 {$name}, so it can't become a bank or card account. Deposit them, or void them, first."],
            $refused(fn () => $chart->change($funds, ['subtype' => 'bank'])),
        );
        $this->assertSame($accounts, DB::table('ledger_accounts')->orderBy('id')->get()->toJson(), 'a refusal changes nothing');
        $this->assertSame($before, $this->digestOfTheBank());

        // Its name may change. One deposited and one void: nothing waits, and the role moves.
        $this->assertSame('Waiting to be paid in', $chart->change($funds, ['name' => 'Waiting to be paid in'])->name);
        $this->deposit($this->depositForm([$one], [], ['deposit_date' => '2027-05-10']));
        $this->assertStringStartsWith("1 customer's payment is waiting in 1050 Waiting to be paid in, so the role stays with it. Deposit it, or void it, first.", $refused(fn () => $chart->change($till->id, ['role' => 'undeposited_funds']))[1]);
        $this->voidPayment($two);
        $this->assertSame('undeposited_funds', $chart->change($till->id, ['role' => 'undeposited_funds'])->role);
        $this->assertNull(LedgerAccount::query()->findOrFail($funds)->role);
        $this->assertSame([], app(BankCheck::class)->run());
    }
}
