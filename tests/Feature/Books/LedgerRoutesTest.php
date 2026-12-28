<?php

namespace Tests\Feature\Books;

use App\Journal\JournalDrafts;
use App\Ledger\EntryInput;
use App\Ledger\LedgerCheckRecord;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Posting;
use App\Ledger\Source;
use App\Models\Contact;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Opening\OpeningBalances;
use App\Support\BooksSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ChecksLedgerInvariants;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * The ledger's invariants through the pages (the framework plan's "Done
 * when" and order step 12):
 *
 *  - every route of the app, with every method, the fixture's ids and the
 *    owner signed in, leaves every posted entry and line exactly as it was;
 *    only the posting routes add, and only add; the ledger check passes after;
 *  - on each of the ledger's change routes (every POST), a refused request
 *    writes nothing (a refused post keeps the draft it saved, by design, and
 *    the ledger is untouched);
 *  - someone other than the owner gets 403 on each of them even with a form
 *    that would have worked, and nothing is written;
 *  - "Check the ledger now" keeps one result each time, and nothing else.
 */
class LedgerRoutesTest extends TestCase
{
    use ChecksLedgerInvariants;
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    /** The routes that may add to the ledger's tables, and only add. */
    private const POSTING_ROUTES = ['journal.store', 'journal.update', 'journal.post', 'journal.reverse.store', 'opening.store', 'opening.import.confirm', 'close.store', 'close.year.store', 'close.reopen.store'];

    private function on(string $moment): void
    {
        $this->travelTo(CarbonImmutable::parse($moment, 'UTC'));
    }

    /** @return array<string, string> */
    private function parameters(RouteDefinition $route): array
    {
        $values = ['entry' => '50', 'draft' => '1', 'account' => '1', 'contact' => '1', 'year' => '2026', 'file' => 'icon-192.png', 'fallbackPlaceholder' => 'nowhere'];
        $parameters = [];

        foreach ($route->parameterNames() as $name) {
            $parameters[$name] = $values[$name] ?? '1';
        }

        return $parameters;
    }

    private function url(RouteDefinition $route): string
    {
        $uri = $route->uri();

        foreach ($this->parameters($route) as $name => $value) {
            $uri = str_replace(['{'.$name.'}', '{'.$name.'?}'], $value, $uri);
        }

        return '/'.ltrim($uri, '/');
    }

    public function test_every_route_with_every_method_leaves_every_posted_entry_and_line_as_it_was(): void
    {
        $this->writeTheLarkspurLedger();
        $owner = $this->signInTheOwner();
        $this->on('2027-02-01 12:00:00');
        $before = $this->ledgerSnapshot();
        $sent = 0;
        $errors = [];
        $second = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                // A fresh session each time (a sign-out or "lock now" before must not hide the next route), the owner signed in.
                $this->flushSession();
                $this->actingAs($owner);
                $this->on(sprintf('2027-02-01 12:%02d:%02d', intdiv($second, 60) % 60, $second % 60));
                $second++;

                $response = $this->call($method, $this->url($route));
                $sent++;

                if ($response->getStatusCode() >= 500) {
                    $errors[] = "{$method} {$this->url($route)}: {$response->getStatusCode()}";
                }

                $name = (string) $route->getName();
                $this->assertOnlyAdded($before, "after {$method} {$this->url($route)}");

                foreach (['ledger_entries', 'ledger_lines'] as $table) {
                    if (! in_array($name, self::POSTING_ROUTES, true)) {
                        $this->assertSame(count($before[$table]), DB::table($table)->count(), "{$method} {$this->url($route)} adds nothing to {$table}");
                    }
                }

                $before = $this->ledgerSnapshot();
            }
        }

        $this->assertGreaterThan(500, $sent);
        $this->assertSame([], $errors, 'no route fails on the fixture\'s ids');

        // The posting routes with forms that work: they add, and only add.
        $this->flushSession();
        $this->actingAs($owner);
        $this->on('2027-02-01 13:00:00');
        $cash = (int) DB::table('ledger_accounts')->where('code', '1010')->value('id');
        $supplies = (int) DB::table('ledger_accounts')->where('code', '6050')->value('id');
        $lines = [1 => ['account' => (string) $supplies, 'debit' => '25.00', 'credit' => '', 'contact' => '', 'memo' => ''], 2 => ['account' => (string) $cash, 'debit' => '', 'credit' => '25.00', 'contact' => '', 'memo' => '']];
        $entries = DB::table('ledger_entries')->count();

        $this->post(route('journal.store'), ['form_key' => (string) Str::uuid(), 'date' => '2027-02-01', 'memo' => 'Paper', 'lines' => $lines, 'action' => 'post'])->assertRedirect();
        $this->assertOnlyAdded($before, 'after posting a new entry');
        $this->on('2027-02-01 13:00:01');
        $this->post(route('journal.reverse.store', 50), ['date' => '2027-02-01', 'memo' => ''])->assertRedirect();
        $this->assertOnlyAdded($before, 'after reversing an entry in closed books');
        $this->on('2027-02-01 13:00:02');
        $this->post(route('close.store'), ['through' => '2027-01-31'])->assertRedirect(route('close'));
        $this->assertOnlyAdded($before, 'after closing');

        $this->assertSame($entries + 2, DB::table('ledger_entries')->count());
        $this->assertTheLedgerInvariantsHold(['2026-12-31', '2027-01-31', '2027-02-01']);
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    /**
     * The fixture's chart and contacts, its opening entry, J-0001 on January
     * 15, the books closed through January 31, a draft not posted, and the
     * clock on March 2, 2026.
     */
    private function books(): JournalDraft
    {
        $this->on('2026-01-01 12:00:00');
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
        $this->on('2026-01-01 12:00:00');
        $opening = self::larkspurYear()['entries'][0];
        app(OpeningBalances::class)->enter($opening['date'], $this->larkspurLines($opening['lines']), $opening['memo']);
        $this->on('2026-01-15 12:00:00');
        app(Posting::class)->post(new EntryInput(new Source('test', 1, 'posted'), '2026-01-15', 'Rent', 'journal', [
            new LineInput($this->accountIds['6010'], 85000, $this->contactIds['cedar']),
            new LineInput($this->accountIds['1010'], -85000),
        ]));
        $this->on('2026-02-03 12:00:00');
        app(Lock::class)->close('2026-01-31');
        $this->on('2026-02-04 12:00:00');
        $draft = app(JournalDrafts::class)->create('2026-02-04', 'Stamps', $this->larkspurDraftLines([['account' => '6050', 'amount' => 500], ['account' => '1010', 'amount' => -500]]));
        $this->on('2026-03-02 12:00:00');

        return $draft;
    }

    /** @return array<int, array<string, string>> */
    private function lines(string $debitCode, string $creditCode, string $amount): array
    {
        return [
            1 => ['account' => (string) $this->accountIds[$debitCode], 'debit' => $amount, 'credit' => '', 'contact' => '', 'memo' => ''],
            2 => ['account' => (string) $this->accountIds[$creditCode], 'debit' => '', 'credit' => $amount, 'contact' => '', 'memo' => ''],
        ];
    }

    /** The ledger itself: entries, lines, numbers and lock changes. */
    private function assertTheLedgerIsUntouched(array $before, string $what): void
    {
        foreach (['ledger_entries', 'ledger_lines', 'sequences', 'lock_changes'] as $table) {
            $this->assertSame($before[$table], DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(), "{$what}: {$table} is unchanged");
        }
    }

    public function test_a_refused_request_on_each_ledger_change_route_writes_nothing(): void
    {
        $draft = $this->books();
        $entry = LedgerEntry::query()->where('number', 'J-0001')->firstOrFail();
        $contact = Contact::query()->findOrFail($this->contactIds['cedar']);
        $month = (new BooksSettings)->fiscalYearStartMonth();
        $csv = static fn (string $name, string $text): UploadedFile => UploadedFile::fake()->createWithContent($name, $text);

        // Each: route, parameters, form, the status the page answers with, and whether nothing at all is written
        // (false: a refused post keeps the draft it saved, and only the ledger must be untouched).
        $refused = [
            'a new entry with an amount that is not one' => ['journal.store', [], ['form_key' => (string) Str::uuid(), 'date' => '2026-03-02', 'memo' => 'Paper', 'lines' => $this->lines('6050', '1010', 'twelve'), 'action' => 'post'], 422, true],
            'a new entry dated in closed books' => ['journal.store', [], ['form_key' => (string) Str::uuid(), 'date' => '2026-01-20', 'memo' => 'Paper', 'lines' => $this->lines('6050', '1010', '12.00'), 'action' => 'post'], 422, false],
            'a new entry on the lock date' => ['journal.store', [], ['form_key' => (string) Str::uuid(), 'date' => '2026-01-31', 'memo' => 'Paper', 'lines' => $this->lines('6050', '1010', '12.00'), 'action' => 'post'], 422, false],
            'a draft changed elsewhere' => ['journal.update', ['draft' => $draft->id], ['version' => $draft->version + 1, 'date' => '2026-03-02', 'memo' => 'Stale', 'lines' => $this->lines('6050', '1010', '6.00'), 'action' => 'post'], 409, true],
            'a draft posted into closed books' => ['journal.update', ['draft' => $draft->id], ['version' => $draft->version, 'date' => '2026-01-31', 'memo' => 'Stamps', 'lines' => $this->lines('6050', '1010', '5.00'), 'action' => 'post'], 422, false],
            'the question answered for a draft changed since' => ['journal.post', ['draft' => $draft->id], ['version' => $draft->version + 5], 409, true],
            'a reversal on the lock date' => ['journal.reverse.store', ['entry' => $entry->id], ['date' => '2026-01-31', 'memo' => ''], 422, true],
            'a reversal with no date' => ['journal.reverse.store', ['entry' => $entry->id], ['date' => '', 'memo' => '', 'copy' => '1'], 422, true],
            'the opening entry corrected in closed books' => ['opening.store', [], ['date' => '2026-01-01', 'lines' => $this->lines('1010', '3900', '10.00'), 'action' => 'post'], 302, true],
            'an opening trial balance once one is posted' => ['opening.import.preview', [], ['date' => '2026-01-01', 'file' => $csv('tb.csv', "account,debit,credit\n1010,10.00,\n3900,,10.00\n")], 302, true],
            'an opening import confirmed with nothing previewed' => ['opening.import.confirm', [], [], 302, true],
            'an account with a code in use' => ['accounts.store', [], ['code' => '6050', 'name' => 'Postage', 'subtype' => 'expense', 'description' => ''], 422, true],
            'the standard chart over a chart' => ['accounts.standard', [], [], 302, true],
            'an account without a name' => ['accounts.update', ['account' => $this->accountIds['6020']], ['code' => '6020', 'name' => '', 'subtype' => 'expense', 'description' => ''], 422, true],
            'an account with a balance retired' => ['accounts.retire', ['account' => $this->accountIds['1010']], [], 422, true],
            'an account restored that is not retired' => ['accounts.restore', ['account' => $this->accountIds['1010']], [], 302, true],
            'a chart file with a refused row' => ['accounts.import.preview', [], ['file' => $csv('chart.csv', "code,name,type,subtype,role,description,contra,retired_on\n6091,,expense,expense,,,,\n")], 422, true],
            'a chart import confirmed while a row is refused' => ['accounts.import.confirm', [], [], 422, true],
            'a contact neither customer nor vendor' => ['contacts.store', [], ['name' => 'Nobody'], 422, true],
            'a contact without a name' => ['contacts.update', ['contact' => $contact->id], ['name' => '', 'vendor' => '1'], 422, true],
            'a contact restored that is not retired' => ['contacts.restore', ['contact' => $contact->id], [], 302, true],
            'a close with no date' => ['close.store', [], [], 302, true],
            'a close with a date that is not one' => ['close.store', [], ['through' => 'March'], 302, true],
            'a reopen with no date' => ['close.reopen.store', [], ['through' => '', 'reason' => 'A late bill'], 422, true],
            'a close that is not a month end' => ['close.store', [], ['through' => '2026-02-14'], 302, true],
            'a close not later than the lock' => ['close.store', [], ['through' => '2026-01-31'], 302, true],
            'a year close of a year not ended' => ['close.year.store', ['year' => 2026], [], 302, true],
            'a year close of a later year' => ['close.year.store', ['year' => 2027], [], 302, true],
            'a reopen without a reason' => ['close.reopen.store', [], ['through' => 'nothing', 'reason' => ''], 422, true],
            'the fiscal year moved after the first posting' => ['general.books.update', [], ['fiscal_year_start_month' => '4'], 302, true],
        ];

        foreach ($refused as $what => [$name, $parameters, $form, $status, $nothingAtAll]) {
            $before = $this->ledgerSnapshot();
            $response = $this->post(route($name, $parameters), $form);
            $this->assertSame($status, $response->getStatusCode(), "{$what}: ".mb_substr(strip_tags((string) $response->getContent()), 0, 600));

            if ($nothingAtAll) {
                $this->assertNothingWritten($before, $what);
            } else {
                $this->assertTheLedgerIsUntouched($before, $what);
            }
        }

        $this->assertSame($month, (new BooksSettings)->fiscalYearStartMonth(), 'the fiscal year did not move');
        $this->assertSame(2, LedgerEntry::query()->count());
        $this->assertTheLedgerInvariantsHold(['2026-01-31', '2026-03-02']);

        // Every POST route of the ledger was tried here, or is never refused (retiring a contact; the ledger check).
        $tried = array_unique(array_column($refused, 0));
        $posts = array_values(array_filter(array_map(static fn (RouteDefinition $route): string => (string) $route->getName(), Route::getRoutes()->getRoutes()), static function (string $name): bool {
            $route = Route::getRoutes()->getByName($name);

            return $route !== null && in_array('POST', $route->methods(), true) && preg_match('/^(journal|accounts|contacts|close|opening|ledger\.check|general\.books)/', $name) === 1;
        }));
        $this->assertSame([], array_values(array_diff($posts, [...$tried, 'contacts.retire', 'ledger.check'])), 'every ledger change route has a refusal here');
    }

    public function test_someone_other_than_the_owner_gets_403_on_every_change_route_and_nothing_is_written(): void
    {
        $draft = $this->books();
        $entry = LedgerEntry::query()->where('number', 'J-0001')->firstOrFail();
        $other = User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']);
        $this->actingAs($other);
        $csv = static fn (string $name, string $text): UploadedFile => UploadedFile::fake()->createWithContent($name, $text);

        // Forms that would work for the owner.
        $forms = [
            'journal.store' => [[], ['form_key' => (string) Str::uuid(), 'date' => '2026-03-02', 'memo' => 'Paper', 'lines' => $this->lines('6050', '1010', '12.00'), 'action' => 'post']],
            'journal.update' => [['draft' => $draft->id], ['version' => $draft->version, 'date' => '2026-03-02', 'memo' => 'Stamps', 'lines' => $this->lines('6050', '1010', '5.00'), 'action' => 'post']],
            'journal.post' => [['draft' => $draft->id], ['version' => $draft->version]],
            'journal.reverse.store' => [['entry' => $entry->id], ['date' => '2026-03-02', 'memo' => '', 'copy' => '1']],
            'opening.store' => [[], ['date' => '2026-01-01', 'lines' => $this->lines('1010', '3900', '10.00'), 'action' => 'post']],
            'opening.import.preview' => [[], ['date' => '2026-01-01', 'file' => $csv('tb.csv', "account,debit,credit\n1010,10.00,\n3900,,10.00\n")]],
            'opening.import.confirm' => [[], []],
            'accounts.store' => [[], ['code' => '6091', 'name' => 'Postage', 'subtype' => 'expense', 'description' => '']],
            'accounts.standard' => [[], []],
            'accounts.update' => [['account' => $this->accountIds['6020']], ['code' => '6020', 'name' => 'Renamed', 'subtype' => 'expense', 'description' => '']],
            'accounts.retire' => [['account' => $this->accountIds['6020']], []],
            'accounts.restore' => [['account' => $this->accountIds['6110']], []],
            'accounts.import.preview' => [[], ['file' => $csv('chart.csv', "code,name,type,subtype,role,description,contra,retired_on\n6091,Courier,expense,expense,,,,\n")]],
            'accounts.import.confirm' => [[], []],
            'contacts.store' => [[], ['name' => 'Someone new', 'vendor' => '1']],
            'contacts.update' => [['contact' => $this->contactIds['cedar']], ['name' => 'Renamed', 'vendor' => '1']],
            'contacts.retire' => [['contact' => $this->contactIds['cedar']], []],
            'contacts.restore' => [['contact' => $this->contactIds['cedar']], []],
            'close.store' => [[], ['through' => '2026-02-28']],
            'close.year.store' => [['year' => 2026], []],
            'close.reopen.store' => [[], ['through' => 'nothing', 'reason' => 'A late bill']],
            'ledger.check' => [[], []],
            'general.books.update' => [[], ['fiscal_year_start_month' => '4']],
        ];

        foreach ($forms as $name => [$parameters, $form]) {
            $before = $this->ledgerSnapshot();
            $this->post(route($name, $parameters), $form)->assertForbidden();
            $this->assertNothingWritten($before, "{$name} by someone other than the owner");
        }

        $this->assertNotNull(Route::getRoutes()->getByName('general.books.update'));
        $this->assertSame(1, (new BooksSettings)->fiscalYearStartMonth());
    }

    public function test_check_the_ledger_now_keeps_one_result_each_time_and_nothing_else(): void
    {
        $this->books();
        $before = $this->ledgerSnapshot();

        $this->post(route('ledger.check'))->assertRedirect(route('about.show').'#ledger-check');

        $after = $this->ledgerSnapshot();
        $this->assertSame(count($before['activity_history']) + 1, count($after['activity_history']));
        $before['activity_history'] = array_slice($after['activity_history'], 0, count($before['activity_history']));
        $before['activity_history'][] = end($after['activity_history']);
        $this->assertNothingWritten($before, 'the ledger check adds its one history line and nothing else');
        $this->assertSame('ledger.checked', end($after['activity_history'])['action']);

        $last = app(LedgerCheckRecord::class)->last();
        $this->assertSame([true, 2, DB::table('ledger_lines')->count()], [$last['passed'], $last['entries'], $last['lines']]);
        $this->assertTrue($last['debits']->equals($last['credits']));

        // A fault found later is what the next result says; the earlier one stays in the history.
        // ledger-write-ok: a test corrupts a copy of the ledger
        DB::table('ledger_entries')->where('number', 'J-0001')->update(['memo' => 'Changed outside the app']);
        $this->on('2026-03-02 12:00:05');
        $this->post(route('ledger.check'))->assertRedirect();
        $this->assertFalse(app(LedgerCheckRecord::class)->last()['passed']);
        $this->assertSame('chain_broken', app(LedgerCheckRecord::class)->lastFailed()['faults'][0]['code']);
        $this->assertSame(2, DB::table('activity_history')->where('action', 'ledger.checked')->count());
    }
}
