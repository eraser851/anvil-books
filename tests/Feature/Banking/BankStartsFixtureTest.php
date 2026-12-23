<?php

namespace Tests\Feature\Banking;

use App\Banking\BankBalance;
use App\Banking\BankStartReading;
use App\Banking\BankStarts;
use App\Banking\LineAtStart;
use App\Ledger\Refused;
use App\Models\BankStart;
use App\Models\BankStartItem;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ChecksLedgerInvariants;
use Tests\Support\GivesBankStarts;
use Tests\Support\ReplaysLarkspurExpenses;
use Tests\TestCase;

/**
 * The bank fixture's starts (tests/Support/LarkspurBank) given through the
 * service, on the three earlier fixtures replayed: each gives the figures of
 * expected.json, and each attempt about a start ends as the fixture says and
 * changes nothing. The fixture's names are turned into the service's in one
 * place, startFields().
 *
 * Four attempts name a start and are refused by later steps, a reversal of a
 * settled entry (two) and two matches: what they will be refused for is read
 * here from BankStartReading.
 */
class BankStartsFixtureTest extends TestCase
{
    use ChecksLedgerInvariants;
    use GivesBankStarts;
    use ReplaysLarkspurExpenses;
    use RunsOnEngines;

    /** @return array<string, mixed> */
    private static function bank(string $file): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Support/LarkspurBank/{$file}.json")), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * A start of the fixture as the service takes it: the account's code, the balance as typed ("owed" on a card), and
     * each outstanding document's money line on the account.
     *
     * @param  array<string, mixed>  $start
     * @return array<string, mixed>
     */
    private function startFields(array $start): array
    {
        return [
            'account_id' => $this->accountId($start['account']),
            'start_date' => $start['start_date'],
            'bank_minor' => BankBalance::stored($start['balance']['amount'], $start['balance']['owed']),
            'outstanding' => array_map(fn (string $key): int => $this->lineOf($key, $start['account'])->id, $start['outstanding']),
        ];
    }

    /** The money line of a replayed expense on an account. */
    private function lineOf(string $key, string $account): LedgerLine
    {
        return LedgerLine::query()
            ->where('entry_id', Expense::query()->findOrFail($this->replayedExpenses[$key])->entry_id)
            ->where('account_id', $this->accountId($account))
            ->sole();
    }

    public function test_the_fixtures_starts_and_every_attempt_about_one(): void
    {
        $bank = self::bank('bank');
        $expected = self::bank('expected');
        $this->replayLarkspurExpenses();
        $this->travelTo("{$bank['setup']['date']} 12:00:00");
        $starts = array_filter($bank['events'], static fn (array $event): bool => $event['type'] === 'bank_start');
        $attempts = array_column($bank['not_posted'], null, 'key');
        $service = app(BankStarts::class);
        $entries = LedgerEntry::query()->count();

        // A cent off: refused, with the difference.
        $attempt = $attempts['start-a-cent-off'];
        $before = $this->digestOfTheBooks();

        try {
            $service->give($this->startFields($attempt['bank_start']), md5($attempt['key']));
            $this->fail('A start a cent off is refused.');
        } catch (Refused $refused) {
            $this->assertSame($attempt['refused_because'], $refused->reasons());
            $this->assertStringContainsString('The bank\'s balance is $0.01 more than it comes to: 4,897.65 in the books and 850.00 outstanding make 5,747.65.', $refused->getMessage());
        }

        $this->assertSame($before, $this->digestOfTheBooks());

        // The three starts, on the days they are done.
        $given = [];

        foreach ($starts as $event) {
            $this->travelTo("{$event['done_on']} 12:00:00");
            $given[$event['key']] = $service->give($this->startFields($event), md5($event['key']));
        }

        $this->assertCount(3, $given);
        $this->assertSame($expected['bank_starts'], array_map(fn (string $key, BankStart $start): array => [
            'id' => $start->id,
            'key' => $key,
            'account' => $start->account->code,
            'start_date' => $start->start_date,
            'bank' => $start->bank_minor,
            'books' => $start->book_minor,
            'last_entry_id' => $start->last_entry_id,
            'done_on' => $start->started_at->format('Y-m-d'),
            'outstanding' => $start->items->map(fn (BankStartItem $item): array => [
                'id' => $item->id,
                'key' => array_search(Expense::query()->where('entry_id', $item->ledgerLine?->entry_id)->value('id'), $this->replayedExpenses, true),
                'money_line' => "{$item->ledgerLine?->entry->number} line {$item->ledgerLine?->line_no}",
                'date' => $item->ledgerLine?->entry_date,
                'amount' => $item->amount_minor,
            ])->all(),
        ], array_keys($given), $given));
        $this->assertSame([$expected['last_ids']['bank_starts'], $expected['last_ids']['bank_start_items']], [(int) DB::table('bank_starts')->max('id'), (int) DB::table('bank_start_items')->max('id')]);
        $this->assertSame($entries, LedgerEntry::query()->count(), 'no start posts');
        $this->assertSame('$125.00 owed', BankBalance::words($given['start-card']->account, $given['start-card']->bank_minor));

        // The form sent twice answers with the first.
        $attempt = $attempts['start-form-twice'];
        $this->assertSame(['repeat', 'returns_existing'], [$attempt['action'], $attempt['outcome']]);
        $before = $this->digestOfTheBooks();
        $form = array_column($starts, null, 'key')[$attempt['of']];
        $this->assertSame($given[$attempt['of']]->id, $service->give($this->startFields($form), md5($attempt['of']))->id);
        $this->assertSame($before, $this->digestOfTheBooks());

        $this->assertTheLaterStepsCanReadWhy($attempts, $given['start-checking']);
        $this->assertTheLedgerCheckPasses();
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('PASS: 3 bank starts checked;', $output);
    }

    /**
     * What steps 8 and 10 will refuse with, as the start says it.
     *
     * @param  array<string, array<string, mixed>>  $attempts
     */
    private function assertTheLaterStepsCanReadWhy(array $attempts, BankStart $start): void
    {
        $reading = app(BankStartReading::class);

        foreach (['reverse-journal-settled', 'reverse-journal-under-a-statement'] as $key) {
            $this->assertSame(['entry_settled'], $attempts[$key]['refused_because']);
            $this->assertSame($start->id, $reading->settling((int) LedgerEntry::query()->where('number', $attempts[$key]['entry'])->value('id'))?->id, $key);
        }

        foreach (['start-item-by-its-line' => ['start_item_by_its_line', LineAtStart::StartItem], 'settled-line-in-a-match' => ['money_line_settled', LineAtStart::Settled]] as $key => [$reason, $at]) {
            $this->assertSame([$reason], $attempts[$key]['refused_because']);
            $this->assertSame($at, $reading->at($this->lineOf($attempts[$key]['match']['money'][0], '1010')), $key);
        }
    }
}
