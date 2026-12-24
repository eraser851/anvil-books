<?php

namespace Tests\Feature\Banking;

use App\Banking\UndepositedFunds;
use App\Ledger\Dates;
use App\Ledger\Refused;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesDeposits;
use Tests\TestCase;

/**
 * Generated payments, deposits, voids and returns, against a record of its own
 * of what was asked for. Whatever is tried goes through exactly when a plain
 * reading of the rules says so; after it, no payment is in two standing
 * deposits; and on every date undeposited funds holds the payments that waited
 * then and the other entries on it, to the cent.
 */
class DepositsStressTest extends TestCase
{
    use MakesDeposits;
    use RunsOnEngines;

    private const DAYS = 9;

    private Randomizer $dice;

    /** @var array<int, array{amount: int, date: string, funds: bool, void: string|null, deposit: int|null, freed: string}> by payment id */
    private array $payments = [];

    /** @var array<int, array{date: string, payments: list<int>, void: string|null, returned: bool}> by deposit id */
    private array $deposits = [];

    private int $journal = 0;

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        return ['1' => [1], '2' => [2], '3' => [3], '4' => [4], '5' => [5], '6' => [6]];
    }

    private function day(int $from = 1): string
    {
        return sprintf('2027-05-%02d', $this->dice->getInt($from, self::DAYS + 1));
    }

    /** @template T of int @param list<T> $of @return T|null */
    private function one(array $of): ?int
    {
        return $of === [] ? null : $of[$this->dice->getInt(0, count($of) - 1)];
    }

    /** @param Closure(): mixed $write */
    private function attempt(bool $allowed, Closure $write, string $what): mixed
    {
        try {
            $written = $write();
            $this->assertTrue($allowed, "{$what}: went through, and should not have");

            return $written;
        } catch (Refused $refused) {
            $this->assertFalse($allowed, "{$what}: ".$refused->getMessage());

            return null;
        }
    }

    private function receive(): void
    {
        $funds = $this->dice->getInt(1, 5) > 1;
        $date = $this->day();
        $payment = $this->payment($this->dice->getInt(1, 4) * 2500, $date, $funds ? '1050' : '1010');
        $this->payments[$payment->id] = ['amount' => $payment->amount_minor, 'date' => $date, 'funds' => $funds, 'void' => null, 'deposit' => null, 'freed' => ''];
    }

    private function payIn(): void
    {
        $ids = array_keys($this->payments);
        // Mostly payments that wait, now and then any at all.
        $from = $this->dice->getInt(1, 4) > 1 ? array_keys(array_filter($this->payments, static fn (array $payment): bool => $payment['funds'] && $payment['void'] === null && $payment['deposit'] === null)) : $ids;
        $chosen = array_values(array_unique(array_filter([$this->one($from), $this->one($from), $this->one($from)])));
        $fee = [0, 0, -100, -2600, 300][$this->dice->getInt(0, 4)];
        $date = $this->day(4);
        $total = $fee + array_sum(array_map(fn (int $id): int => $this->payments[$id]['amount'], $chosen));
        $allowed = $total > 0;

        foreach ($chosen as $id) {
            $payment = $this->payments[$id];
            $allowed = $allowed && $payment['funds'] && $payment['void'] === null && $payment['deposit'] === null && $date >= $payment['date'] && $date >= $payment['freed'];
        }

        $deposit = $this->attempt($allowed, fn () => $this->deposit($this->depositForm($this->dice->shuffleArray($chosen), $fee === 0 ? [] : [['6030', $fee]], ['deposit_date' => $date])), 'a deposit of '.implode(', ', $chosen)." on {$date}");

        if ($deposit !== null) {
            $this->deposits[$deposit->id] = ['date' => $date, 'payments' => $chosen, 'void' => null, 'returned' => false];

            foreach ($chosen as $id) {
                $this->payments[$id]['deposit'] = $deposit->id;
            }
        }
    }

    private function undoADeposit(): void
    {
        $id = $this->one(array_keys(array_filter($this->deposits, static fn (array $deposit): bool => $deposit['void'] === null)));

        if ($id === null) {
            return;
        }

        $date = $this->day(3);
        $void = $this->attempt($date >= $this->deposits[$id]['date'] && ! $this->deposits[$id]['returned'], fn () => $this->voidDeposit(Deposit::query()->findOrFail($id), $date), "the void of deposit {$id} on {$date}");

        if ($void !== null) {
            $this->deposits[$id]['void'] = $date;

            foreach ($this->deposits[$id]['payments'] as $payment) {
                $this->payments[$payment]['deposit'] = null;
                $this->payments[$payment]['freed'] = max($this->payments[$payment]['freed'], $date);
            }
        }
    }

    private function undoAPayment(): void
    {
        $id = $this->one(array_keys(array_filter($this->payments, static fn (array $payment): bool => $payment['void'] === null)));

        if ($id === null) {
            return;
        }

        $date = $this->day(3);
        $payment = $this->payments[$id];

        if ($this->attempt($payment['deposit'] === null && $date >= $payment['date'] && $date >= $payment['freed'], fn () => $this->voidPayment(CustomerPayment::query()->findOrFail($id), $date), "the void of payment {$id} on {$date}") !== null) {
            $this->payments[$id]['void'] = $date;
        }
    }

    /** The bank takes a payment back: written by the test, as order step 10 will. */
    private function takeBack(): void
    {
        $id = $this->one(array_keys(array_filter($this->payments, static fn (array $payment): bool => $payment['deposit'] !== null && $payment['void'] === null)));

        if ($id === null) {
            return;
        }

        $deposit = (int) $this->payments[$id]['deposit'];
        $date = max($this->day(), $this->deposits[$deposit]['date']);
        $this->voidPastItsDeposit($id, $date, 'The bank returned this payment.', md5("returned {$id}"));
        $this->returnRow(CustomerPayment::query()->findOrFail($id), $date);
        $this->payments[$id]['void'] = $date;
        $this->deposits[$deposit]['returned'] = true;
    }

    /** What waited on a date, by the test's own record: each payment from its date, less its time in each deposit, until its void. */
    private function waitedOn(string $date): int
    {
        $waited = 0;

        foreach ($this->payments as $id => $payment) {
            $in = array_filter($this->deposits, static fn (array $deposit): bool => in_array($id, $deposit['payments'], true) && $deposit['date'] <= $date && ($deposit['void'] === null || $deposit['void'] > $date));
            $waited += $payment['funds'] && $payment['date'] <= $date && ($payment['void'] === null || $payment['void'] > $date) && $in === [] ? $payment['amount'] : 0;
        }

        return $waited;
    }

    private function assertItHolds(string $after): void
    {
        $standing = DB::table('deposit_lines')->whereNotNull('customer_payment_id')
            ->whereNotIn('deposit_id', DB::table('voids')->where('document_type', 'deposit')->select('document_id'))->orderBy('id')->pluck('customer_payment_id')->all();
        $this->assertSame(array_values(array_unique($standing)), $standing, "{$after}: no payment is in two standing deposits");

        $funds = app(UndepositedFunds::class);

        for ($day = 1; $day <= self::DAYS + 1; $day++) {
            $date = sprintf('2027-05-%02d', $day);
            $on = $funds->on($date);
            $this->assertSame($this->waitedOn($date), $on['waiting']->minor(), "{$after}: what waited on {$date}");
            $this->assertSame($this->booksOn('1050', $date), $on['balance']->minor());
            $other = array_sum(array_map(static fn (array $line): int => $line['amount']->minor(), $on['other']));
            $this->assertSame($on['balance']->minor(), $this->waitedOn($date) + $other, "{$after}: the account on {$date}");
            $this->assertLessThanOrEqual($this->journal, count($on['other']));
        }

        $waiting = array_map(static fn (array $row): array => [Dates::plain((string) $row['payment']->payment_date), $row['payment']->id], $funds->waiting());
        $sorted = $waiting;
        sort($sorted);
        $this->assertSame($sorted, $waiting, 'oldest first');
        $expected = array_keys(array_filter($this->payments, static fn (array $payment): bool => $payment['funds'] && $payment['void'] === null && $payment['deposit'] === null));
        $ids = array_column($waiting, 1);
        sort($ids);
        $this->assertSame($expected, $ids, "{$after}: what waits now");
    }

    #[DataProvider('seeds')]
    public function test_undeposited_funds_is_always_what_waits(int $seed): void
    {
        $this->startDepositBooks();
        $this->dice = new Randomizer(new Mt19937($seed));

        for ($step = 0; $step < 90; $step++) {
            $roll = $this->dice->getInt(1, 100);
            match (true) {
                $step < 4 || $roll <= 35 => $this->receive(),
                $roll <= 65 => $this->payIn(),
                $roll <= 80 => $this->undoADeposit(),
                $roll <= 90 => $this->undoAPayment(),
                $roll <= 96 => $this->takeBack(),
                default => [$this->journal++, $this->moneyLine($this->day(), $this->dice->getInt(1, 900), '1050')],
            };
            $this->assertItHolds("seed {$seed}, step {$step}");
        }

        $this->assertGreaterThan(2, count($this->deposits), 'the seed made something');
        $this->assertTheBooksHold();
    }
}
