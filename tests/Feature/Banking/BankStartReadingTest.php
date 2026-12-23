<?php

namespace Tests\Feature\Banking;

use App\Banking\BankStartReading;
use App\Banking\BankStarts;
use App\Banking\LineAtStart;
use App\Banking\MoneyItem;
use App\Models\LedgerLine;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\GivesBankStarts;
use Tests\TestCase;

/**
 * What a bank start settles and what it leaves open (BankStartReading), on
 * small books: a line up to the start is settled; one ticked is the start's
 * item, which stands for it; one dated later, or posted later with an earlier
 * date, is open and shows as outstanding; an old item counts by its own date;
 * and with the start taken off nothing is settled.
 */
class BankStartReadingTest extends TestCase
{
    use GivesBankStarts;
    use RunsOnEngines;

    private BankStartReading $reading;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->reading = app(BankStartReading::class);
    }

    /** @param list<MoneyItem> $items @return list<array{int|null, int|null, string, int}> */
    private static function told(array $items): array
    {
        return array_map(static fn (MoneyItem $item): array => [$item->startItemId, $item->ledgerLineId, $item->date, $item->amountMinor], $items);
    }

    public function test_settled_ticked_and_open_lines_are_told_apart(): void
    {
        $settled = $this->moneyLine('2027-04-20', -1100);
        $ticked = $this->moneyLine('2027-04-28', -85000);
        $sameDay = $this->moneyLine('2027-04-30', 700);
        $dated = $this->moneyLine('2027-05-02', -1300);
        $other = $this->moneyLine('2027-04-20', -1100, '1020');

        foreach ([$settled, $ticked, $dated] as $line) {
            $this->assertSame(LineAtStart::Open, $this->reading->at($line), 'no start, nothing settled');
        }

        $start = $this->giveStart($this->startForm(['outstanding' => [$ticked->id], 'old_items' => [['date' => '2025-12-22', 'number' => '988', 'amount_minor' => -4000]]]));
        $late = $this->moneyLine('2027-04-15', -2200);

        $this->assertSame(
            [LineAtStart::Settled, LineAtStart::StartItem, LineAtStart::Settled, LineAtStart::Open, LineAtStart::Open, LineAtStart::Open],
            array_map($this->reading->at(...), [$settled, $ticked, $sameDay, $dated, $other, $late]),
        );

        // What is settled is every line of the account up to the start but the one ticked, and what it adds up to is known.
        $this->assertSame($start->book_minor + 85000, (int) $this->reading->settledLines($start)->sum('amount_minor'));
        $this->assertSame(
            LedgerLine::query()->where('account_id', $start->account_id)->count() - 3,
            $this->reading->settledLines($start)->count(),
        );

        // Nothing is counted twice or left out: settled and open together are the books' balance and the old item.
        [$check, $old] = $start->items->all();
        $open = $this->reading->open($start, '2027-05-10');
        $this->assertSame([
            [$old->id, null, '2025-12-22', -4000],
            [null, $late->id, '2027-04-15', -2200],
            [$check->id, $ticked->id, '2027-04-28', -85000],
            [null, $dated->id, '2027-05-02', -1300],
        ], self::told($open));
        $this->assertSame([true, false, true, false], array_map(static fn (MoneyItem $item): bool => $item->isStartItem(), $open));
        $this->assertSame($this->booksOn('1010', '2027-05-10') - 4000, (int) $this->reading->settledLines($start)->sum('amount_minor') + array_sum(array_column($open, 'amountMinor')));

        // By a day, and by the last entry a finished statement keeps.
        $this->assertSame([$old->id, null, $check->id], array_column($this->reading->open($start, '2027-05-01'), 'startItemId'));
        $this->assertSame([null, $ticked->id, $dated->id], array_column($this->reading->open($start, '2027-05-10', $start->last_entry_id), 'ledgerLineId'));
        $this->assertSame([$old->id], array_column($this->reading->open($start, '2026-06-30'), 'startItemId'));
    }

    public function test_the_entry_of_a_settled_line_names_the_start_that_settles_it(): void
    {
        $settled = $this->moneyLine('2027-04-20', -1100);
        $ticked = $this->moneyLine('2027-04-28', -85000);
        $moved = $this->moneyLine('2027-04-21', -5000, '1020', '1010');
        $start = $this->giveStart($this->startForm(['outstanding' => [$ticked->id]]));
        $late = $this->moneyLine('2027-04-15', -2200);

        $this->assertSame($start->id, $this->reading->settling($settled->entry_id)?->id);
        $this->assertSame($start->id, $this->reading->settling($moved->entry_id)?->id, 'a transfer, by its line on the started account');
        $this->assertNull($this->reading->settling($ticked->entry_id), 'the bank had not shown it');
        $this->assertNull($this->reading->settling($late->entry_id));

        app(BankStarts::class)->takeOff($start);
        $this->assertNull($this->reading->standing($start->account_id));
        $this->assertSame([LineAtStart::Open, LineAtStart::Open], [$this->reading->at($settled), $this->reading->at($ticked)]);
        $this->assertNull($this->reading->settling($settled->entry_id));

        // Given again, what was late is in the books by then.
        $again = $this->giveStart($this->startForm(), 'again');
        $this->assertSame([$again->id, LineAtStart::Settled, LineAtStart::Settled], [$this->reading->standing($start->account_id)?->id, $this->reading->at($late), $this->reading->at($ticked)]);
    }
}
