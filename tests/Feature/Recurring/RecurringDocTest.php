<?php

namespace Tests\Feature\Recurring;

use App\Ledger\ChartOfAccounts;
use App\Models\Contact;
use App\Models\Schedule;
use App\Recurring\DueDates;
use App\Recurring\ExpensesThatFit;
use App\Recurring\ScheduleDates;
use App\Recurring\ScheduleForms;
use App\Recurring\Schedules;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysLarkspurRecurring;
use Tests\Support\SendsBillForms;
use Tests\TestCase;

/**
 * docs/recurring.md held to the code, as docs/expenses.md is: each refusal its
 * tables give is asked of the pages and must be what they say, each limit is the
 * code's constant, each example is the recurring fixture's, the names of buttons
 * and pages are the pages' own, and every address under /recurring is told of.
 */
class RecurringDocTest extends TestCase
{
    use ReadsBookPages;
    use ReplaysLarkspurRecurring;
    use RunsOnEngines;
    use SendsBillForms;

    /** What the guide has to say of each address, so that a new page cannot come without it. */
    private const TOLD_OF = [
        'recurring' => 'Recurring › **Due** lists every date up to today',
        'recurring.schedules' => 'Recurring › **Schedules** lists them',
        'recurring.schedules.new' => '**New schedule**',
        'recurring.schedules.create' => '**Repeat this**',
        'recurring.schedules.store' => '**Save the schedule**',
        'recurring.schedules.show' => "## A schedule's page",
        'recurring.schedules.edit' => '### Changing one',
        'recurring.schedules.update' => '**A change reaches every date not answered yet,**',
        'recurring.schedules.retire' => '### Retiring one',
        'recurring.schedules.retire.store' => '**A retired schedule is not brought back.**',
        'recurring.link' => '### This is the one',
        'recurring.link.store' => 'the date is answered with that expense',
        'recurring.make' => '### Make it',
        'recurring.make.store' => '**An invoice** becomes a draft',
        'recurring.skip' => '### Skip',
        'recurring.skip.store' => '**A skip is final.**',
    ];

    public function test_every_address_under_recurring_is_told_of(): void
    {
        $names = array_values(array_filter(array_map(static fn ($route): string => (string) $route->getName(), iterator_to_array(Route::getRoutes()->getIterator(), false)), static fn (string $name): bool => $name === 'recurring' || str_starts_with($name, 'recurring.')));
        $this->assertEqualsCanonicalizing(array_keys(self::TOLD_OF), $names);

        foreach (self::TOLD_OF as $name => $words) {
            $this->assertStringContainsString($words, self::doc(), $name);
        }
    }

    /** @return array<string, array{0: int, 1: Closure(): TestResponse}> each refusal of the tables in their order, with the status it is answered with */
    private function attempts(): array
    {
        $cedar = (string) Contact::query()->where('name', 'Cedar Lane Properties')->value('id');
        $line = fn (string $account, string $amount): array => ['account' => (string) $this->accountId($account), 'amount' => $amount, 'memo' => ''];
        $entry = fn (string $account, string $debit, string $credit): array => ['account' => (string) $this->accountId($account), 'debit' => $debit, 'credit' => $credit, 'contact' => '', 'memo' => ''];
        $new = fn (array $typed, string $kind = 'bill'): TestResponse => $this->post(route('recurring.schedules.store', $kind), $typed + [
            'action' => 'save', 'form_key' => '', 'name' => 'Storage', 'every' => '1', 'unit' => 'month', 'first_date' => '2028-02-01', 'last_date' => '', 'times' => '', 'memo' => '',
            'vendor' => $cedar, 'amount' => '60.00', 'lines' => [1 => $line('6010', '60.00')],
        ]);
        $change = fn (string $schedule, array $typed): TestResponse => $this->post($url = route('recurring.schedules.update', $this->named($schedule)), ['action' => 'save'] + $typed + $this->openForm($url));
        $at = fn (string $route, string $schedule, string $date, int $attempt = 1, mixed ...$more): string => route($route, [$this->named($schedule), $date, $attempt, ...$more]);

        return [
            'no name' => [422, fn () => $new(['name' => ''])],
            'how often' => [422, fn () => $new(['every' => '0'])],
            'no first date' => [422, fn () => $new(['first_date' => ''])],
            'before the books' => [422, fn () => $new(['first_date' => '2020-12-01'])],
            'last before first' => [422, fn () => $new(['last_date' => '2028-01-01'])],
            'times' => [422, fn () => $new(['times' => '0'])],
            'both ends' => [422, fn () => $new(['last_date' => '2028-12-01', 'times' => '12'])],
            'no vendor' => [422, fn () => $new(['vendor' => ''])],
            'an empty line' => [422, fn () => $new(['lines' => [1 => $line('6010', '')]])],
            'an empty amount' => [422, fn () => $new(['amount' => ''])],
            'lines and amount' => [422, fn () => $new(['amount' => '61.00'])],
            'unbalanced' => [422, fn () => $new(['lines' => [1 => $entry('6020', '53.50', ''), 2 => $entry('1300', '', '53.00')]], 'journal')],
            'left out' => [422, fn () => $change('Rent', ['first_date' => '2027-12-05'])],
            'changed elsewhere' => [409, fn () => $change('Rent', ['version' => '99'])],
            'change of a retired one' => [200, fn () => $this->followingRedirects()->post(route('recurring.schedules.update', $this->named('Hosting')), ['action' => 'save', 'version' => '2', 'name' => 'Hosting'])],
            'retire a changed one' => [409, fn () => $this->post(route('recurring.schedules.retire.store', $this->named('Rent')), ['version' => '99'])],

            'no amount' => [422, function () use ($at): TestResponse {
                $url = $at('recurring.make', 'Electricity', '2028-01-20');

                return $this->post($url, ['action' => 'record'] + $this->openForm($url));
            }],
            'old window' => [409, fn (): TestResponse => $this->oldWindow],
            'answered' => [409, fn () => $this->post($at('recurring.skip.store', 'Rent', '2028-01-01', 2), ['reason' => ''])],
            'not due yet' => [409, fn () => $this->post($at('recurring.skip.store', 'Rent', '2028-02-01'), ['reason' => ''])],
            'not a date' => [409, fn () => $this->post($at('recurring.skip.store', 'Rent', '2028-01-02'), ['reason' => ''])],
            'retired' => [409, fn () => $this->post($at('recurring.make.store', 'Hosting', '2028-01-29'))],
            'to repair' => [200, function (): TestResponse {
                app(ChartOfAccounts::class)->retire($this->accountId('6050'));

                return $this->get(route('recurring'));
            }],
            'link of a void one' => [409, fn () => $this->post($at('recurring.link.store', 'Web address', '2028-01-04', 1, 8))],
            'link of a named one' => [409, fn () => $this->post($at('recurring.link.store', 'Web address', '2028-01-04', 1, 34))],
            'reason too long' => [422, fn () => $this->post($at('recurring.skip.store', 'Electricity', '2028-01-20'), ['reason' => str_repeat('a', DueDates::REASON_LIMIT + 1)])],
        ];
    }

    private function named(string $name): Schedule
    {
        return Schedule::query()->where('name', $name)->sole();
    }

    public function test_every_refusal_in_the_tables_is_what_the_pages_say(): void
    {
        $this->guideBooks();
        $said = $this->saidInTheTables();
        $attempts = $this->attempts();
        $this->assertSameSize($said, $attempts, 'one attempt for each row, in the tables\' order');
        $written = $this->written();

        foreach (array_keys($attempts) as $index => $what) {
            [$status, $attempt] = $attempts[$what];
            $html = (string) $attempt()->assertStatus($status)->getContent();
            $this->assertStringContainsString($said[$index], $this->textOf($html, '//*[contains(@class, "error-summary") or contains(@class, "notice") or contains(@class, "line-kind")]'), "{$what}: it is said as the reason");
        }

        $this->assertSame($written, $this->written(), 'nothing was recorded');
    }

    public function test_the_limits_are_the_codes_own(): void
    {
        foreach ([
            'up to '.ScheduleForms::NAME_LIMIT.' characters: "Rent"',
            'a whole number from 1 to '.ScheduleForms::MOST_EVERY.'.',
            'a whole number from 1 to '.ScheduleForms::MOST_TIMES.'.',
            'dated within '.ExpensesThatFit::DAYS.' days of the due date',
            'or a date within '.ExpensesThatFit::DAYS.' days.',
            'You can give a reason, up to '.DueDates::REASON_LIMIT.' characters.',
        ] as $said) {
            $this->assertStringContainsString($said, self::doc());
        }

        $this->assertSame(['week', 'month'], Schedule::UNITS);
        $this->assertStringContainsString('Weeks and months only.', self::doc());
    }

    public function test_every_date_and_amount_is_the_fixtures_own(): void
    {
        $doc = self::doc();
        $expected = self::recurringFixture('expected');
        $schedules = array_column($expected['schedules'], null, 'name');
        $bills = array_column($expected['vendor_bills'], null, 'label');
        $insurance = $schedules['Insurance used'];
        $dollars = static fn (int $cents): string => '$'.self::plainCents($cents);
        $each = $dollars($insurance['amount']);
        $all = $dollars($insurance['amount'] * $insurance['times']);

        foreach ([
            'which set up its schedules on December 1, 2027',
            "Larkspur paid {$all} for twelve months and put it on 1300 Prepaid insurance. A schedule for {$insurance['times']} times, at each month's end, moves {$each} to 6020 Insurance, and the form says that {$insurance['times']} times {$each} is {$all} in all.",
            'every 2 weeks from Friday, December 17',
            "On January 4, 2028 Larkspur voided January's rent, which had the wrong amount, and made it once more.",
        ] as $sentence) {
            $this->assertStringContainsString($sentence, $doc);
        }

        $this->assertSame(['2027-12-01'], array_values(array_unique(array_column($schedules, 'made_on'))));
        $this->assertSame([2, 'week', '2027-12-17'], [$schedules["Owner's draw"]['every'], $schedules["Owner's draw"]['unit'], $schedules["Owner's draw"]['first_date']]);
        $this->assertSame('Friday', date('l', (int) strtotime('2027-12-17 12:00 UTC')));
        $this->assertSame(['2028-01-04', '2028-01-01', '2028-01-04'], [$bills['Bill 11']['void']['date'], $bills['Bill 12']['bill_date'], $bills['Bill 12']['recorded_on']]);
        $this->assertNotSame($bills['Bill 11']['total'], $bills['Bill 12']['total']);
        // The month-end dates it gives.
        $this->assertStringContainsString('Monthly from January 31, 2028 gives February 29, March 31 and April 30; from the 30th it gives February 29 and March 30.', $doc);
        $this->assertSame(['2028-01-31', '2028-02-29', '2028-03-31', '2028-04-30'], (new ScheduleDates('2028-01-31', 1, 'month'))->through('2028-04-30'));
        $this->assertSame(['2028-01-30', '2028-02-29', '2028-03-30'], (new ScheduleDates('2028-01-30', 1, 'month'))->through('2028-04-01'));
    }

    public function test_the_words_it_puts_in_bold_and_quotes_are_the_pages_own(): void
    {
        $this->guideBooks();
        app(ChartOfAccounts::class)->retire($this->accountId('6050'));
        $electricity = $this->named('Electricity');
        $tuning = $this->replayedInvoices['issue-tuning-jan'];
        $doc = self::doc();

        // The page it is on => what the guide says is there.
        $pages = [
            [route('recurring'), ['Due', 'Make it', 'Skip', 'Change the schedule', "It can't be made:", 'Asked for']],
            [route('recurring.schedules'), ['Schedules', 'New schedule']],
            [route('recurring.schedules.create', 'journal'), ['Name', 'Update dates', 'Save the schedule']],
            [route('recurring.schedules.edit', $electricity), ['A change reaches every date not answered yet']],
            [route('recurring.schedules.retire', $electricity), ['Retire']],
            [route('expenses.bills.show', 12), ['Repeat this', 'Void', 'Void and copy']],
            [route('expenses.show', 37), ['Repeat this']],
            [route('sales.invoice', $tuning), ['Repeat this']],
            [route('sales.invoice.void', $tuning), ['Void and copy to a new draft']],
            [route('journal.create'), ['Reverse on']],
        ];

        foreach ($pages as [$url, $words]) {
            $this->assertPageSays((string) $this->get($url)->assertOk()->getContent(), ...$words);

            foreach ($words as $word) {
                $this->assertStringContainsString($word, $doc, $url);
            }
        }
    }

    public function test_it_and_the_index_and_the_pages_beside_it_link_to_each_other(): void
    {
        foreach (['README.md' => 'docs/recurring.md', 'docs/README.md' => 'recurring.md', 'docs/accounting.md' => 'recurring.md', 'docs/bills.md' => 'recurring.md', 'docs/expenses.md' => 'recurring.md', 'docs/invoicing.md' => 'recurring.md', 'docs/databases.md' => 'recurring.md'] as $page => $link) {
            $this->assertStringContainsString("]({$link}", (string) file_get_contents(base_path($page)), $page);
        }
    }

    /** @return array<string, int> what a refusal may not add to */
    private function written(): array
    {
        $rows = [];

        foreach (['schedules', 'schedule_lines', 'schedule_occurrences', 'vendor_bills', 'expenses', 'invoice_drafts', 'journal_drafts', 'ledger_entries', 'voids'] as $table) {
            $rows[$table] = DB::table($table)->count();
        }

        return $rows + ['versions' => (int) DB::table('schedules')->sum('version')];
    }

    /** @return list<string> what each row of the refusals' tables quotes, in their order */
    private function saidInTheTables(): array
    {
        $said = [];

        foreach (array_slice(explode("| What | What it says | What to do |\n|---|---|---|\n", self::doc()), 1) as $table) {
            foreach (explode("\n", (string) strstr($table, "\n\n", true)) as $row) {
                $this->assertSame(1, preg_match('/^\| .+? \| "(.+)" \| [^|]*\|$/', $row, $found), $row);
                $said[] = $found[1];
            }
        }

        return $said;
    }

    private TestResponse $oldWindow;

    /**
     * The fixture's books on January 31, 2028, with one page sent on December 15 from before its
     * draft was discarded; and three schedules more, for what the fixture's five have no date for.
     */
    private function guideBooks(): void
    {
        $this->replayLarkspurRecurring(after: function (array $event): void {
            if (($event['key'] ?? null) === 'discard-tuning-dec') {
                $this->oldWindow = $this->post(route('recurring.make.store', [$this->named('Monthly tuning'), '2027-12-15', 1]));
            }
        });
        $vendor = static fn (string $name): int => (int) Contact::query()->where('name', $name)->value('id');
        $make = fn (string $kind, string $name, string $first, string $contact, string $account, ?int $amount): Schedule => app(Schedules::class)->create($kind, [
            'name' => $name, 'every' => 1, 'unit' => 'month', 'first_date' => $first, 'last_date' => null, 'times' => null, 'contact_id' => $vendor($contact), 'memo' => null,
            'account_id' => $kind === Schedule::KIND_EXPENSE ? $this->accountId('2010') : null, 'method' => null, 'lines' => [['account_id' => $this->accountId($account), 'amount_minor' => $amount, 'memo' => null]],
        ]);
        $make(Schedule::KIND_EXPENSE, 'Electricity', '2028-01-20', 'Corliss Fuel and Auto', '6030', null);
        $make(Schedule::KIND_EXPENSE, 'Software', '2028-01-20', 'Pellbrook Hosting', '6050', 4000);
        $make(Schedule::KIND_EXPENSE, 'Web address', '2028-01-04', 'Pellbrook Hosting', '6100', 12000);
    }

    private static function doc(): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(base_path('docs/recurring.md')));
    }

    private function textOf(string $html, string $path): string
    {
        $found = (new \DOMXPath($this->loadHtml($html)))->query($path);

        return trim((string) preg_replace('/\s+/u', ' ', implode(' ', array_map(static fn (\DOMNode $node): string => $node->textContent, iterator_to_array($found)))));
    }
}
