<?php

namespace Tests\Feature\Recurring;

use App\Banking\BankImports;
use App\Banking\ImportTicks;
use App\Banking\WaitingFiles;
use App\Contacts\Contacts;
use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateCopies;
use App\Estimates\EstimateDrafts;
use App\Estimates\EstimateReader;
use App\Estimates\EstimateReading;
use App\Estimates\Estimates;
use App\Estimates\EstimateState;
use App\Expenses\Receipts;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Journal\JournalDrafts;
use App\Ledger\ChartOfAccounts;
use App\Models\Estimate;
use App\Models\EstimateDraft;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\JournalDraftLine;
use App\Models\Schedule;
use App\Models\Transfer;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Recurring\DueDates;
use App\Recurring\DueLine;
use App\Recurring\DueList;
use App\Recurring\Schedules;
use Closure;
use DOMXPath;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\OpensEveryAddress;
use Tests\Support\ReplaysLarkspurRecurring;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * "Nothing is recorded without a person choosing it" (the recurring documents
 * plan's "Done when"): the books of every fixture, with dates due of every
 * kind, and every address of the application opened by the owner. Nothing is
 * written: no row of any table, no file, and no statement that would write one
 * is sent, but for what keeps the visit itself (KEEPS_THE_VISIT). A month
 * later, with more dates due, every address is opened again, and still nothing.
 *
 * The addresses are the application's own list of routes, so a page added later
 * is opened too, or fails here until OpensEveryAddress says how. Each is opened with
 * rows of the books in its address (the first and the last of each kind, and
 * every schedule, date due and draft), and then each link with a question mark
 * that those pages draw, once for each page and each set of names after it: the
 * CSV files, the filters, "Repeat this", "Void and copy". Every row being as it
 * was says too that nothing is posted and no number is taken.
 */
class OpeningEveryPageRecordsNothingTest extends TestCase
{
    use AssertsStrictMarkup;
    use MakesReceiptFiles;
    use OpensEveryAddress;
    use ReplaysLarkspurRecurring;
    use RunsOnEngines;
    use SnapshotsBooks;

    /** The tables a visit may write, and why. Sessions and the cache are kept in the database here, as an install keeps them. */
    private const KEEPS_THE_VISIT = [
        'sessions' => 'who is signed in, and what a page said once',
        'cache' => 'how often an address was asked for, for its limit',
        'cache_locks' => 'the lock of such a count',
    ];

    /** The addresses that have no page of their own to show an owner of these books, and why. They are opened all the same. */
    private const NO_PAGE_HERE = [
        'install.welcome' => 'the install is set up',
        'install.database' => 'the same', 'install.restore' => 'the same', 'install.import' => 'the same', 'install.owner' => 'the same', 'install.business' => 'the same', 'install.currency' => 'the same', 'install.fiscal-year' => 'the same', 'install.chart' => 'the same', 'install.done' => 'the same',
        'login' => 'the owner is signed in', 'lock.show' => 'and the app is not locked',
        'password.reset' => 'the desktop app only, with a pass from its menu',
        'opening.form' => 'the opening entry is posted', 'opening.import' => 'the same',
        'sales.write-off' => 'it leads to its invoice',
        'appearance.custom' => 'no style of the owner\'s own', 'appearance.everyone' => 'the same', 'appearance.omarchy' => 'not that desktop', 'branding.logo' => 'no logo',
        'appearance.preview' => 'it is asked with the colors to try',
        'about.notices' => 'the file is made with a release',
        'storage.local' => 'a signed address, which no page gives', '{fallbackPlaceholder}' => 'no such page',
    ];

    /** @var list<int> a contact of neither kind and a vendor, each with a copied invoice draft */
    private array $notCustomers = [];

    /** @var list<string> the statements sent that write */
    private array $writes = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database', 'cache.default' => 'database']);
    }

    public function test_every_address_of_the_application_opened_on_two_days_writes_nothing(): void
    {
        $this->startTheBooks();
        $this->assertTheDatesDue('2028-03-02', [
            ['Studio cleaning', '2027-12-20', 1], ['Studio cleaning', '2028-01-20', 1], ["Owner's draw", '2028-02-11', 1], ['Monthly tuning', '2028-02-15', 2], ['To repair', '2028-02-15', 1], ['Studio cleaning', '2028-02-20', 1],
            ['Domain names', '2028-02-20', 1], ["Owner's draw", '2028-02-25', 1], ['Rent', '2028-03-01', 1],
        ]);
        $first = $this->openEverything();

        $this->assertTheDatesDue('2028-04-03', [
            ['Studio cleaning', '2027-12-20', 1], ['Studio cleaning', '2028-01-20', 1], ["Owner's draw", '2028-02-11', 1], ['Monthly tuning', '2028-02-15', 2], ['To repair', '2028-02-15', 1], ['Studio cleaning', '2028-02-20', 1],
            ['Domain names', '2028-02-20', 1], ["Owner's draw", '2028-02-25', 1], ['Rent', '2028-03-01', 1], ["Owner's draw", '2028-03-10', 1], ['Monthly tuning', '2028-03-15', 1], ['To repair', '2028-03-15', 1],
            ['Studio cleaning', '2028-03-20', 1], ['Domain names', '2028-03-20', 1], ["Owner's draw", '2028-03-24', 1], ['Insurance used', '2028-03-31', 1], ['Rent', '2028-04-01', 1],
        ]);
        $later = $this->openEverything();
        $this->assertGreaterThan($first + 10, $later, 'more dates are due, so there are more addresses');

        // The same watch over a button pressed: what is watched for is seen.
        $this->watched(fn () => $this->post(route('recurring.make.store', [$this->replayedSchedules['schedule-tuning'], '2028-03-15', 1]))->assertRedirect());
        $this->assertStringContainsString('schedule_occurrences', implode(' ', $this->writes));
        $this->assertStringContainsString('invoice_drafts', implode(' ', $this->writes));
    }

    /** The recurring fixture to its end, and what an owner may leave lying about after it. */
    private function startTheBooks(): void
    {
        $this->replayLarkspurRecurring();
        $this->travelTo('2028-02-29 12:00:00');
        $dates = app(DueDates::class);
        $schedules = app(Schedules::class);
        $of = static fn (string $name): Schedule => Schedule::query()->where('name', $name)->sole();
        $new = fn (string $name, string $first, string $account, string $contact = 'pellbrook'): Schedule => $schedules->create(Schedule::KIND_EXPENSE, [
            'name' => $name, 'contact_id' => $this->customerIds[$contact], 'account_id' => $this->accountId('2010'), 'method' => 'card', 'every' => 1, 'unit' => 'month', 'first_date' => $first,
            'lines' => [['account_id' => $this->accountId($account), 'amount_minor' => 12000, 'memo' => null]],
        ]);

        // One with a date in closed books, one an expense may be the one for, one to be repaired, and one retired with a date due.
        $new('Studio cleaning', '2027-12-20', '6060');
        $new('Domain names', '2028-02-20', '6060', 'keyline');
        $this->recordFromTheFixture('expense', ['date' => '2028-02-21', 'vendor' => 'keyline', 'paid_from' => '2010', 'amount' => 12000, 'method' => 'card', 'reference' => null, 'memo' => null, 'lines' => [['account' => '6060', 'amount' => 12000, 'memo' => null]]], 'domain names');
        $given = app(ChartOfAccounts::class)->create(['code' => '6990', 'name' => 'Given up', 'type' => 'expense', 'subtype' => 'expense']);
        $this->accountIds['6990'] = $given->id;
        $new('To repair', '2028-02-15', '6990');
        app(ChartOfAccounts::class)->retire($given);
        $schedules->retire($new('Old storage', '2028-02-01', '6060'), 1);

        // A date due again, an invoice's draft not issued yet, and an entry's with "Reverse on" not posted yet.
        app(InvoiceDrafts::class)->discard($dates->make($of('Monthly tuning'), '2028-02-15', 1)->document->id);
        $this->replayedBills['rent'] = $dates->make($of('Rent'), '2028-02-01', 1)->document->id;
        app(InvoiceDrafts::class)->create(['contact_id' => $this->customerIds['pinecrest'], 'issue_date' => '2028-02-28', 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '1']]]);
        $entry = $dates->make($of('Insurance used'), '2028-02-29', 1)->document;
        $this->assertInstanceOf(JournalDraft::class, $entry);
        app(JournalDrafts::class)->update($entry, 1, '2028-02-29', 'Insurance used', $entry->lines()->get()->map(static fn (JournalDraftLine $line): array => $line->only(['account_id', 'amount_minor', 'contact_id', 'memo']))->all(), '2028-03-01');

        // At the bank, two lines nobody recorded yet: one a rule may know, and money back that may be a payment returned.
        app(BankImports::class)->type($this->accountId('1010'), [
            ['date' => '2028-02-28', 'description' => 'NORTHGATE PARKING', 'check_number' => null, 'amount_minor' => -750],
            ['date' => '2028-02-28', 'description' => 'RETURNED ITEM', 'check_number' => null, 'amount_minor' => -33000],
        ], new ImportTicks, md5('lines'));
        // And one on the card that a document of the books matches, and an account the bank has no start for.
        app(BankImports::class)->type($this->accountId('2010'), [['date' => '2028-02-21', 'description' => 'KEYLINE DOMAINS', 'check_number' => null, 'amount_minor' => -12000]], new ImportTicks, md5('a line that matches'));
        $this->accountIds['1090'] = app(ChartOfAccounts::class)->create(['code' => '1090', 'name' => 'Reserve', 'type' => 'asset', 'subtype' => 'bank'])->id;

        // Estimates: one replaced and the one that replaced it, one answered, a draft that could be issued and one with nothing in it.
        $offers = app(EstimateDrafts::class);
        $offer = fn (string $date): EstimateDraft => $offers->create(['contact_id' => $this->customerIds['pinecrest'], 'estimate_date' => $date, 'good_until' => '2028-03-15', 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '1']]]);
        app(Estimates::class)->issue($offers->replacing(app(Estimates::class)->issue($offer('2028-02-20'))));
        app(EstimateAnswers::class)->record(app(Estimates::class)->issue($offer('2028-02-21')), ['answer' => 'accepted', 'date' => '2028-02-28'], md5('an answer'));
        $offer('2028-02-29');
        $offers->create([]);
        $this->estimatesInEveryState();

        // A receipt on each kind of document that keeps them.
        foreach ([VendorBill::query()->findOrFail($this->replayedBills['rent']), VendorCredit::query()->firstOrFail(), Transfer::query()->firstOrFail()] as $document) {
            app(Receipts::class)->attach($document, 'receipt.pdf', $this->receiptPdf(), md5('receipt of '.$document->label()));
        }
    }

    /**
     * An estimate in every state there is, and what the pages of 0.13 show
     * differently: an estimate with a line on an invoice, a line on that and a
     * draft, a line on a corrected draft and a line left; a draft that came too
     * late, and one that waits because a line of the old estimate is invoiced;
     * and drafts copied for a vendor and for a contact of neither kind, who are
     * not customers yet.
     */
    private function estimatesInEveryState(): void
    {
        $offers = app(EstimateDrafts::class);
        $issue = fn (int $contact, string $goodUntil = '2028-04-30'): Estimate => app(Estimates::class)->issue($offers->create(['contact_id' => $contact, 'estimate_date' => '2028-02-21', 'good_until' => $goodUntil, 'lines' => array_map(
            fn (string $work): array => ['description' => $work, 'quantity' => '1', 'unit_price_minor' => 12000, 'account_id' => $this->accountId('4020')], ['Hammers', 'Strings', 'Pedals', 'Case'],
        )]));
        $answer = static fn (Estimate $estimate, string $answer) => app(EstimateAnswers::class)->record($estimate, ['answer' => $answer, 'date' => '2028-02-28'], md5("{$answer} {$estimate->id}"));
        $copy = static fn (Estimate $estimate, array $lines, bool $again = false): InvoiceDraft => app(EstimateCopies::class)->toInvoiceDraft($estimate, $lines, $again, md5(json_encode([$estimate->id, $lines, $again])));
        $pinecrest = $this->customerIds['pinecrest'];

        $answer($issue($pinecrest), 'declined');
        $answer($issue($pinecrest), 'withdrawn');
        $issue($pinecrest, '2028-02-25');

        $part = $issue($pinecrest);
        $waits = $offers->replacing($part);
        app(Invoices::class)->issue($copy($part, [1]));
        $copy($part, [1, 2], true);
        app(DocumentVoids::class)->voidAndCopy(app(Invoices::class)->issue($copy($part, [3])), '2028-02-29', 'A wrong address', md5('corrected'));

        $twice = $issue($pinecrest);
        [$first, $late] = [$offers->replacing($twice), $offers->replacing($twice)];
        app(Estimates::class)->issue($first);

        foreach (['Oxbrindle Village Hall' => false, 'Oxbrindle Joinery' => true] as $name => $vendor) {
            $this->notCustomers[] = app(Contacts::class)->create(['name' => $name, 'is_customer' => false, 'is_vendor' => $vendor])->id;
            $copy($issue(end($this->notCustomers)), [1, 2, 3, 4]);
        }

        $states = array_map(static fn (EstimateReading $reading): string => $reading->state->value, app(EstimateReader::class)->now(Estimate::query()->get()));
        $this->assertSame([], array_diff(array_column(EstimateState::cases(), 'value'), $states), 'every state there is');
        $this->assertSame([false, false], [$offers->view($waits)->canIssue(), $offers->view($late)->canIssue()]);
    }

    /** @param list<array{string, string, int}> $due */
    private function assertTheDatesDue(string $day, array $due): void
    {
        $this->travelTo("{$day} 12:00:00");
        $this->assertSame($due, array_map(static fn (DueLine $line): array => [$line->schedule->name, $line->dueDate, $line->attempt], app(DueList::class)->on($day)));
    }

    /** Open every address, and compare what is kept before and after. @return int how many there were */
    private function openEverything(): int
    {
        $this->fillTheAddresses();
        $this->values['account'][] = $this->accountId('1090');
        array_push($this->values['contact'], ...$this->notCustomers);
        // A bank file that waits between two pages of its import; one from the month before is gone.
        $this->values['bank.import.step file'] = [app(WaitingFiles::class)->put($this->accountId('1010'), 'march.csv', "Date,Description,Amount\n2028-03-01,NORTHGATE PARKING,-7.50\n")->id];
        $rows = array_diff_key($this->everyRow(), self::KEEPS_THE_VISIT);
        $files = $this->filesKept();
        $opened = [];
        $links = [];

        $this->watched(function () use (&$opened, &$links, &$names): void {
            foreach ($names = $this->addresses() as $url => $name) {
                $opened[$url] = $this->open($url, $name, $links);
            }

            foreach ($links as [$url, $from]) {
                $opened[$url] ??= $this->open($url, "a link on {$from}", $links, false);
            }
        });

        $this->assertSame([], $this->writes, 'no statement that writes was sent');
        $this->assertSame($rows, array_diff_key($this->everyRow(), self::KEEPS_THE_VISIT), 'every row of every table is as it was');
        $this->assertSame($files, $this->filesKept(), 'and every file kept');

        // Every estimate and every invoice draft has its page here, whatever it reads. Only an estimate's own draft, once issued, leads on.
        foreach (['sales.estimates.show' => 'estimates', 'sales.estimates.pdf' => 'estimates'] as $route => $table) {
            $this->assertSame([200], array_values(array_unique(array_map(static fn (int $id): int => $opened[route($route, $id)], DB::table($table)->pluck('id')->all()))), $route);
        }

        foreach (DB::table('estimate_drafts')->pluck('issued_estimate_id', 'id') as $id => $issued) {
            $this->assertSame($issued === null ? 200 : 302, $opened[route('sales.estimates.drafts.edit', $id)], "estimate draft {$id}");
        }
        $this->assertSame([], array_values(array_diff(array_unique($names), array_keys(self::NO_PAGE_HERE), array_intersect_key($names, array_filter($opened, static fn (int $status): bool => $status === 200)))), 'every other address was opened at least once with a page or a file to show');

        return count($opened);
    }

    /** @param array<string, array{string, string}> $links what is found on the page is added @return int the answer's status */
    private function open(string $url, string $name, array &$links, bool $collect = true): int
    {
        $sent = count($this->writes);
        $response = $this->get($url);
        $status = $response->getStatusCode();
        $this->assertLessThan(500, $status, "{$url} ({$name})");
        $this->assertSame([], array_slice($this->writes, $sent), "{$url} ({$name}) wrote");
        $content = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();

        if ($collect && $status === 200 && str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            foreach ((new DOMXPath($this->loadHtml($content)))->query('//a[contains(@href, "?")]/@href') as $href) {
                $link = $href->nodeValue;

                if (str_starts_with($link, url('/'))) {
                    parse_str((string) parse_url($link, PHP_URL_QUERY), $asked);
                    // The CSV files and the kinds of a list are pages of their own.
                    $of = parse_url($link, PHP_URL_PATH).' '.implode(',', array_keys($asked)).' '.($asked['format'] ?? '').' '.($asked['kind'] ?? '');
                    $links[$of] ??= [$link, $name];
                }
            }
        }

        return $status;
    }

    /** Keep every statement sent that writes a row or changes a table, but for the visit's own. */
    private function watched(Closure $do): void
    {
        $this->writes = [];
        $watching = true;
        DB::listen(function (QueryExecuted $query) use (&$watching): void {
            if ($watching && preg_match('/^\s*(?:insert(?:\s+or)?(?:\s+ignore)?\s+into|update|delete\s+from|replace\s+into|create|alter|drop|truncate)\s+(?:table\s+)?["`]?(\w+)/i', $query->sql, $table) === 1 && ! isset(self::KEEPS_THE_VISIT[$table[1]])) {
                $this->writes[] = $query->sql;
            }
        });

        try {
            $do();
        } finally {
            $watching = false;
        }
    }
}
