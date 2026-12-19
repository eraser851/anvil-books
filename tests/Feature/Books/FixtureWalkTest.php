<?php

namespace Tests\Feature\Books;

use Anvil\Core\Money;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use App\Models\LockChange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * The fixture's first quarter entered THROUGH THE PAGES, as a person would
 * (order step 11): the opening balances on the form, first without the
 * owner's stake so the form offers opening balance equity and the person
 * chooses it; every journal entry of January to March on the new entry form;
 * February's fuel mistake reversed on the reverse page; the books closed
 * through March 31 on the close page. Then a draft dated in 2026 blocks the
 * year close in January 2027. The report pages then draw the fixture's own
 * figures for March 31, 2026 and the first quarter.
 */
class FixtureWalkTest extends TestCase
{
    use ReadsBookPages;
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    /** @param list<array{account: string, amount: int, contact?: string}> $lines @return array<int, array<string, string>> */
    private function formLines(array $lines): array
    {
        $rows = [];

        foreach ($lines as $i => $line) {
            $rows[$i + 1] = [
                'account' => (string) $this->accountIds[$line['account']],
                'debit' => $line['amount'] > 0 ? Money::ofMinor($line['amount'])->plain() : '',
                'credit' => $line['amount'] < 0 ? Money::ofMinor(-$line['amount'])->plain() : '',
                'contact' => isset($line['contact']) ? (string) $this->contactIds[$line['contact']] : '',
                'memo' => '',
            ];
        }

        return $rows;
    }

    private function on(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse($day.' 12:00:00', 'UTC'));
    }

    public function test_the_first_quarter_entered_through_the_pages_gives_the_fixture_figures(): void
    {
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
        $year = self::larkspurYear();
        $expected = self::larkspurExpected();
        $entryIds = [];
        $posted = 0;

        // The opening balances: the first page, then the form without 3900, then the choice.
        $opening = $year['entries'][0];
        $this->on($opening['posted_on']);
        $this->get(route('opening'))->assertOk()->assertSee('What a start date is')->assertSee('Use the form');
        $lines = array_values(array_filter($opening['lines'], static fn (array $line): bool => $line['account'] !== '3900'));
        $refused = $this->post(route('opening.store'), ['date' => $opening['date'], 'memo' => $opening['memo'], 'lines' => $this->formLines($lines), 'action' => 'post'])
            ->assertStatus(422);
        $this->assertPageSays((string) $refused->getContent(), 'The opening entry wasn\'t posted.', 'The difference, $31,367.60', 'Put it in 3900 Opening balance equity', 'A credit line of 31,367.60 is added');
        $this->assertSame(0, LedgerEntry::query()->count(), 'nothing posts until the person chooses');
        $this->assertStringContainsString('name="difference_seen" value="3136760"', (string) $refused->getContent());

        $this->post(route('opening.store'), ['date' => $opening['date'], 'memo' => $opening['memo'], 'lines' => $this->formLines($lines), 'difference' => 'obe', 'difference_seen' => '3136760', 'action' => 'post'])
            ->assertRedirect(route('opening'));
        $this->get(route('opening'))->assertOk()->assertSee('OB-0001')->assertSee('44,255.55 each');
        $entryIds['opening'] = (int) LedgerEntry::query()->where('kind', 'opening')->value('id');
        $posted++;

        // January to March: each journal entry on the new entry form, the reversal on its page.
        foreach (array_slice($year['entries'], 1) as $entry) {
            if ($entry['date'] > '2026-03-31' || $entry['posted_on'] > '2026-03-31') {
                break;
            }

            $this->on($entry['posted_on']);

            if ($entry['kind'] === 'reversal') {
                $original = LedgerEntry::query()->findOrFail($entryIds[$entry['reverses']]);
                $this->get(route('journal.reverse', $original))->assertOk()->assertSee('Reverse '.$original->number);
                $this->post(route('journal.reverse.store', $original), ['date' => $entry['date'], 'memo' => $entry['memo']])->assertRedirect();
            } else {
                $this->post(route('journal.store'), ['form_key' => (string) Str::uuid(), 'date' => $entry['date'], 'memo' => $entry['memo'], 'lines' => $this->formLines($entry['lines']), 'action' => 'post'])
                    ->assertRedirect()
                    ->assertSessionHas('status');
            }

            $entryIds[$entry['key']] = (int) LedgerEntry::query()->orderByDesc('id')->value('id');
            $posted++;
        }

        $this->assertSame($posted, LedgerEntry::query()->count());
        $this->assertSame('J-0051', LedgerEntry::query()->orderByDesc('id')->value('number'));

        // The books closed through March 31 on the close page, on the fixture's day.
        $this->on('2026-04-14');
        $this->get(route('close'))->assertOk()->assertSee('Nothing closed yet')->assertSee('<option value="2026-03-31" selected>March 31, 2026</option>', false);
        $this->post(route('close.store'), ['through' => '2026-03-31'])->assertRedirect(route('close'));
        $this->assertSame('2026-03-31', LockChange::query()->orderByDesc('id')->value('closed_through'));
        $this->get(route('close'))->assertOk()->assertSee('Every close and reopen')->assertSee('Mar 31, 2026');

        // An entry dated in the closed quarter is refused, in the mockups' words.
        $late = $this->post(route('journal.store'), ['form_key' => (string) Str::uuid(), 'date' => '2026-03-20', 'memo' => 'Late', 'lines' => $this->formLines([['account' => '6050', 'amount' => 1000], ['account' => '1010', 'amount' => -1000]]), 'action' => 'post'])->assertStatus(422);
        $this->assertPageSays((string) $late->getContent(), 'This entry wasn\'t posted.', 'The books are closed through March 31, 2026.');
        $this->assertSame($posted, LedgerEntry::query()->count());

        // The refused entry stays a draft until it is discarded.
        $late = JournalDraft::query()->whereNull('posted_entry_id')->firstOrFail();
        $this->post(route('journal.update', $late), ['version' => $late->version, 'action' => 'discard'])->assertRedirect(route('journal.drafts'));
        $this->assertSame(0, JournalDraft::query()->whereNull('posted_entry_id')->count());

        // The reports on March 31, 2026 and for the first quarter, read from the pages.
        $html = $this->get(route('reports', ['date' => '2026-03-31']))->assertOk()->getContent();
        $want = $expected['trial_balances']['2026-03-31'];
        $this->assertSame(
            array_map(static fn (array $row): array => [$row['code'].' '.$row['name'], self::cellCents($row['debit']), self::cellCents($row['credit'])], $want['rows']),
            $this->tableRows($html, 'Trial balance on'),
        );
        $this->assertSame([['Totals', self::plainCents($want['debit_total']), self::plainCents($want['credit_total'])]], $this->tableRows($html, 'Trial balance on', 'tfoot'));

        $want = $expected['balance_sheets']['2026-03-31'];
        $lines = $this->statementLines($this->get(route('reports.balance-sheet', ['date' => '2026-03-31']))->getContent(), 'Balance sheet on');
        $this->assertSame(self::bracketedCents($want['total_assets']), $lines['Total assets']);
        $this->assertSame(self::bracketedCents($want['total_liabilities_and_equity']), $lines['Total liabilities and equity']);
        $this->assertSame(self::bracketedCents($want['net_income_this_year']), $lines['Net income this year']);

        $want = $expected['income_statements']['2026-Q1'];
        $lines = $this->statementLines($this->get(route('reports.income-statement', ['from' => $want['from'], 'to' => $want['to']]))->getContent(), 'Income statement,');
        $this->assertSame(self::bracketedCents($want['net_income']), $lines['Net income']);
        $this->assertSame(self::bracketedCents($want['total_income']), $lines['Total income']);

        $want = $expected['receivables']['2026-03-31'];
        $rows = $this->tableRows($this->get(route('reports.by-contact', ['date' => '2026-03-31']))->getContent(), 'Receivables by contact');
        $this->assertEqualsCanonicalizing(array_map(static fn (string $name, int $amount): array => [$name, self::bracketedCents($amount)], array_keys($want['by_contact']), $want['by_contact']), $rows);

        // A draft dated in 2026 blocks closing the year in January 2027.
        $this->on('2026-12-31');
        $this->post(route('journal.store'), ['form_key' => (string) Str::uuid(), 'date' => '2026-12-31', 'memo' => 'Cedar Lane Properties: workshop utilities, December', 'lines' => $this->formLines([['account' => '6065', 'amount' => 23775], ['account' => '2100', 'amount' => -23775, 'contact' => 'cedar']]), 'action' => 'save'])
            ->assertRedirect();
        $draft = JournalDraft::query()->whereNull('posted_entry_id')->firstOrFail();

        $this->on('2027-01-12');
        $blocked = (string) $this->get(route('close.year', 2026))->assertOk()->assertSee(route('journal.edit', $draft), false)->assertDontSee('Close 2026 through December 31, 2026')->getContent();
        $this->assertPageSays($blocked, 'Close the year 2026', '1 draft is dated December 31, 2026: Cedar Lane Properties: workshop utilities, December, 237.75. Post it or discard it, then close.', 'Cedar Lane Properties: workshop utilities, December', '2026 can be closed when every check passes. One doesn\'t: a draft is dated in the year.', 'Open the draft');
        $this->post(route('close.year.store', 2026))->assertRedirect(route('close.year', 2026));
        $this->assertPageSays((string) $this->get(route('close.year', 2026))->getContent(), 'The year wasn\'t closed.', '1 journal draft dated in fiscal year 2026 is not posted');
        $this->assertSame('2026-03-31', LockChange::query()->orderByDesc('id')->value('closed_through'));
        $this->assertSame($posted, LedgerEntry::query()->count());

        $this->travelBack();
    }
}
