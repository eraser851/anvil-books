<?php

namespace Tests\Feature\History;

use Anvil\Platform\SettingsStore;
use App\Contacts\Contacts;
use App\History\Action;
use App\History\Lines;
use App\Models\Contact;
use App\Models\HistoryEntry;
use App\Models\User;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReadsTheHistory;
use Tests\Support\RecordsBills;
use Tests\Support\SnapshotsBooks;
use Tests\Support\WatchesWrites;
use Tests\TestCase;

/**
 * Settings > History (mockups/books-0.14: BM393 to BM396): the filter, the
 * pages, the days on the business's own clock, who may open it, and that it
 * only reads. The words are HistoryKindsTest's and LarkspurHistoryTest's.
 */
class HistoryPageTest extends TestCase
{
    use ReadsBookPages;
    use ReadsTheHistory;
    use RecordsBills;
    use RunsOnEngines;
    use SnapshotsBooks;
    use WatchesWrites;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    /** The history of before this test's own records, out of the way: in a year nobody asks for. */
    private function onlyWhatFollows(): void
    {
        DB::table('activity_history')->delete();
    }

    private function read(string $html): DOMXPath
    {
        return new DOMXPath($this->loadHtml($html));
    }

    private static function text(DOMXPath $page, string $path): ?string
    {
        $node = $page->query($path)->item(0);

        return $node === null ? null : self::spaced($node->textContent);
    }

    private function named(string $name): Contact
    {
        return app(Contacts::class)->create(['name' => $name, 'is_vendor' => true]);
    }

    /** A change of a made-up item, which is a line whatever else there is. */
    private function change(string $at, string $name = 'Bow rehair', ?string $batch = null): int
    {
        return $this->recordOf(Action::ITEM_CREATED, Action::SUBJECT_ITEM, null, null, ['name' => $name], $at, $batch);
    }

    public function test_the_tab_stands_between_branding_and_export(): void
    {
        foreach (['history', 'branding.edit'] as $page) {
            $this->get(route($page))->assertOk()->assertSeeInOrder(['>Branding<', '>History<', '>Export<'], false);
        }

        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(route('history'), '~').'"\s+aria-current="page"~', (string) $this->get('/settings/history')->getContent());
    }

    public function test_the_page_as_it_is_drawn(): void
    {
        $bill = $this->recordBill($this->billForm(['number' => 'KP-31']), 'a bill');
        $html = $this->historyPage();
        $page = $this->read($html);

        $this->assertSame(['Settings', 'History', 'Newest first'], [self::text($page, '//main//p[@class="eyebrow"]'), self::text($page, '//h1'), self::text($page, '//main//h2')]);
        $this->assertPageSays($html, 'What was recorded and changed, when, and by whom. Nothing here can be edited or removed, and no password or full account number is kept in it.');
        $this->assertSame(['Everything', 'Invoices and credit notes', 'Estimates', 'Money received', 'Expenses and bills', 'Transfers and journal', 'Bank', 'Accounts and contacts', 'Settings and security', 'Checks of the books'], array_map(static fn ($option): string => self::spaced($option->textContent), iterator_to_array($page->query('//select[@id="h-what"]/option'), false)));
        $this->assertNull(self::text($page, '//main//a[.="Show everything"]'));
        $this->assertSame('Bill 1 from Keyline Parts Supply recorded, $50.00', $this->linesOn($html)[0]['what']);
        $this->assertSame('May 10, 2027, 12:00 PM', $this->linesOn($html)[0]['when']);

        $labels = array_map(static fn ($link): string => self::spaced($link->textContent), iterator_to_array($page->query('//nav[@aria-label="Settings"]//a'), false));
        $at = array_search('History', $labels, true);
        $this->assertSame(['Branding', 'History', 'Export'], array_slice($labels, (int) $at - 1, 3));
        $this->assertSame('History', self::text($page, '//nav[@aria-label="Settings"]//a[@aria-current="page"]'));

        // The opened line links what it is about.
        $html = (string) $this->get(route('history.show', $this->linesOn($html)[0]['id']))->assertOk()->getContent();
        $page = $this->read($html);
        $this->assertSame(['History', 'Bill 1 from Keyline Parts Supply recorded, $50.00'], [self::text($page, '//main//p[@class="eyebrow"]'), self::text($page, '//h1')]);
        $link = $page->query('//dl//a[.="Bill 1"]')->item(0);
        $this->assertSame(route('expenses.bills.show', $bill), $link instanceof DOMElement ? $link->getAttribute('href') : null);
        $this->assertSame('History', self::text($page, '//nav[@aria-label="Settings"]//a[@aria-current="page"]'));
    }

    public function test_the_days_are_the_business_s_own_and_both_are_counted(): void
    {
        app(SettingsStore::class)->write(['timezone' => 'America/Chicago']);
        $this->onlyWhatFollows();

        $ids = [
            'just before midnight' => $this->change('2027-03-14 05:59:59'),          // Mar 13, 11:59 PM CST
            'just after midnight' => $this->change('2027-03-14 06:00:00'),           // Mar 14, 12:00 AM CST
            'before the clock goes forward' => $this->change('2027-03-14 07:59:00'), // 1:59 AM CST
            'after it' => $this->change('2027-03-14 08:00:00'),                      // 3:00 AM CDT
            'the last minute of a day of 23 hours' => $this->change('2027-03-15 04:59:59'),
            'the next day' => $this->change('2027-03-15 05:00:00'),
            'the last second of the long day' => $this->change('2027-11-08 05:59:59'),
            'the day after it' => $this->change('2027-11-08 06:00:00'),
        ];
        $on = fn (array $ask): array => array_column($this->linesOn($this->historyPage($ask)), 'id');

        $this->assertSame([$ids['just before midnight']], $on(['to' => '2027-03-13']));
        $this->assertSame(array_reverse(array_slice(array_values($ids), 1, 4)), $on(['from' => '2027-03-14', 'to' => '2027-03-14']));
        $this->assertSame([$ids['the next day']], $on(['from' => '2027-03-15', 'to' => '2027-03-15']));
        $this->assertSame([$ids['the last second of the long day']], $on(['from' => '2027-11-07', 'to' => '2027-11-07']));
        $this->assertSame([$ids['the day after it']], $on(['from' => '2027-11-08']));

        $when = array_column($this->linesOn($this->historyPage()), 'when', 'id');
        $this->assertSame('Mar 13, 2027, 11:59 PM', $when[$ids['just before midnight']]);
        $this->assertSame('Mar 14, 2027, 1:59 AM', $when[$ids['before the clock goes forward']]);
        $this->assertSame('Mar 14, 2027, 3:00 AM', $when[$ids['after it']]);
        $this->get(route('history.show', $ids['after it']))->assertSee('March 14, 2027');
    }

    public function test_the_heading_says_how_many_of_what_and_when(): void
    {
        $this->onlyWhatFollows();
        $this->change('2027-03-05 12:00:00');
        $heading = fn (array $ask): ?string => self::text($this->read($this->historyPage($ask)), '//h2[@id="h-changes"]');

        $this->assertSame('1 change to settings and security in March 2027', $heading(['what' => 'settings', 'from' => '2027-03-01', 'to' => '2027-03-31']));
        $this->change('2027-03-06 12:00:00');
        $this->recordOf(Action::LEDGER_CHECKED, Action::SUBJECT_LEDGER, null, null, ['passed' => true], '2027-03-06 13:00:00');
        $this->assertSame('3 changes in 2027', $heading(['from' => '2027-01-01', 'to' => '2027-12-31']));
        $this->assertSame('1 change on March 5, 2027', $heading(['from' => '2027-03-05', 'to' => '2027-03-05']));
        $this->assertSame('2 changes from March 6, 2027', $heading(['from' => '2027-03-06']));
        $this->assertSame('1 change up to March 5, 2027', $heading(['to' => '2027-03-05']));
        $this->assertSame('3 changes from March 5, 2027 to March 6, 2027', $heading(['from' => '2027-03-05', 'to' => '2027-03-06']));
        $this->assertSame('1 check of the books', $heading(['what' => 'checks']));

        $html = $this->historyPage(['what' => 'checks', 'from' => '2027-05-01']);
        $this->assertPageSays($html, 'No checks of the books in these dates.', 'Choose other dates or another kind of change.');
        $this->assertSame(0, $this->read($html)->query('//main//table | //main//nav[contains(@class, "pager")]')->length);
        $this->assertSame(url('/settings/history'), $this->read($html)->query('//section//a[.="Show everything"]')->item(0)?->attributes?->getNamedItem('href')?->nodeValue);
        $this->assertPageSays($this->historyPage(['what' => 'bank']), 'No bank changes yet.', 'Choose another kind of change.');

        $this->onlyWhatFollows();
        $this->assertPageSays($this->historyPage(), 'No changes yet.');
    }

    public function test_dates_that_cannot_be_read_are_said_at_their_field_and_anything_else_odd_is_passed_over(): void
    {
        $html = $this->historyPage(['what' => 'bank', 'from' => '2027-05-09', 'to' => '2027-05-01'], 422);
        $page = $this->read($html);
        $this->assertSame('"From" is after "To": May 9, 2027 comes after May 1, 2027. Choose a first date on or before the last.', self::text($page, '//p[@id="h-from-error"]'));
        $this->assertSame(1, $page->query('//div[@role="alert"]//a[@href="#h-from"]')->length);
        $this->assertSame(1, $page->query('//option[@value="bank"][@selected]')->length);
        $this->assertSame(0, $page->query('//main//table')->length);
        $this->assertPageSays($this->historyPage(['to' => '2027-02-30'], 422), '"To" isn\'t a date Anvil Books can read.');

        $first = $this->linesOn($this->historyPage());

        foreach ([['what' => 'everything'], ['what' => ['bank']], ['what' => "bank' or 1=1"], ['page' => '0'], ['page' => '-3'], ['page' => 'two'], ['page' => ['2']], ['from' => ['2027-05-09']]] as $ask) {
            $this->assertSame($first, $this->linesOn($this->historyPage($ask)), (string) json_encode($ask));
        }

        foreach (['0', '99999999', '999999999999999999999', 'x', '1/edit'] as $no) {
            $this->get("/settings/history/{$no}")->assertNotFound();
        }

        $this->historyPage(['page' => '99999999999999999999999']);
    }

    public function test_a_page_holds_25_lines_however_many_records_are_behind_them(): void
    {
        $this->onlyWhatFollows();
        $expenses = [];

        for ($i = 1; $i <= 27; $i++) {
            $expenses[] = $this->recordExpense($this->expenseForm(), "expense {$i}")->id;
        }

        $this->assertSame(54, HistoryEntry::query()->count());
        $ask = ['what' => 'expenses', 'from' => '2027-05-10'];
        $html = $this->historyPage($ask);
        $this->assertPageSays($html, '27 changes to expenses and bills from May 10, 2027', 'Changes 1 to 25, the newest.');
        $this->assertCount(25, $this->linesOn($html));
        $older = $this->read($html)->query('//nav[@aria-label="Pages of changes"]//a')->item(0);
        $this->assertSame(['Older changes', url('/settings/history?what=expenses&from=2027-05-10&page=2')], [$older?->textContent, $older?->attributes?->getNamedItem('href')?->nodeValue]);

        $html = $this->historyPage([...$ask, 'page' => 2]);
        $this->assertPageSays($html, 'Changes 26 to 27, the oldest.');
        $this->assertSame(['Expense 2 of ', 'Expense 1 of '], array_map(static fn (array $line): string => substr($line['what'], 0, 13), $this->linesOn($html)));
        $newer = $this->read($html)->query('//nav[@aria-label="Pages of changes"]//a');
        $this->assertSame([1, 'Newer changes', url('/settings/history?what=expenses&from=2027-05-10')], [$newer->length, $newer->item(0)?->textContent, $newer->item(0)?->attributes?->getNamedItem('href')?->nodeValue]);
        $this->assertSame($this->linesOn($html), $this->linesOn($this->historyPage([...$ask, 'page' => 50])));
        $this->assertSame($this->linesOn($html), $this->linesOn($this->historyPage(['page' => 50])), 'also when nothing was counted');

        // The entries behind them are not under the journal, and the address of one leads to its line.
        $this->assertPageSays($this->historyPage(['what' => 'journal']), 'No changes to transfers and the journal yet.');
        $entry = HistoryEntry::query()->where('action', Action::ENTRY_POSTED)->orderBy('id')->firstOrFail();
        $line = HistoryEntry::query()->where('action', Action::EXPENSE_RECORDED)->where('subject_id', $expenses[0])->firstOrFail();
        $this->get(route('history.show', $entry))->assertRedirect(route('history.show', $line));
    }

    public function test_nothing_of_weight_is_hidden_by_a_mark_it_shares(): void
    {
        $this->onlyWhatFollows();
        $batch = '3f0e2f7c-0000-4000-8000-000000000001';
        $two = [$this->change('2027-05-10 12:00:00', 'One', $batch), $this->change('2027-05-10 12:00:00', 'Two', $batch)];
        $posted = $this->recordOf(Action::ENTRY_POSTED, Action::SUBJECT_ENTRY, 90000, null, ['number' => 'J-9000'], '2027-05-10 12:00:00', $batch);
        $account = $this->recordOf(Action::ACCOUNT_CREATED, Action::SUBJECT_ACCOUNT, 90000, null, ['code' => '9000', 'name' => 'Odd'], '2027-05-10 12:00:00', $batch);

        $alone = '3f0e2f7c-0000-4000-8000-000000000002';
        $first = $this->recordOf(Action::ENTRY_REVERSED, Action::SUBJECT_ENTRY, 90001, null, ['number' => 'J-9001'], '2027-05-10 12:00:00', $alone);
        $last = $this->recordOf(Action::ENTRY_POSTED, Action::SUBJECT_ENTRY, 90002, null, ['number' => 'J-9002'], '2027-05-10 12:00:00', $alone);

        $this->assertSame([$last, ...array_reverse($two)], array_column($this->linesOn($this->historyPage()), 'id'));
        $lines = new Lines;
        $under = static fn (int $id): array => $lines->foldedInto(HistoryEntry::query()->findOrFail($id))->pluck('id')->all();
        $this->assertSame([[], [$posted, $account], [$first]], [$under($two[0]), $under($two[1]), $under($last)]);
    }

    public function test_a_number_given_again_after_a_draft_was_discarded_does_not_mix_the_two_up(): void
    {
        $draft = Action::SUBJECT_INVOICE_DRAFT;
        $contact = $this->customerOnly()->id;
        $this->onlyWhatFollows();
        $values = ['contact_id' => $contact, 'version' => 1, 'lines' => []];
        $schedule = DB::table('schedules')->insertGetId(['kind' => 'invoice', 'name' => 'Monthly tuning', 'contact_id' => $contact, 'every' => 1, 'unit' => 'month', 'first_date' => '2027-05-01', 'version' => 1, 'created_at' => '2027-05-01 08:00:00', 'updated_at' => '2027-05-01 08:00:00']);
        $answer = function (int $id, string $at, string $due) use ($schedule): int {
            $said = ['due_date' => $due, 'attempt' => 1, 'answer' => 'made', 'document_type' => 'invoice_draft', 'document_id' => $id, 'reason' => null];
            DB::table('schedule_occurrences')->insert($said + ['schedule_id' => $schedule, 'recorded_at' => $at]);

            return $this->recordOf(Action::SCHEDULE_DATE_ANSWERED, Action::SUBJECT_SCHEDULE, $schedule, null, $said, $at);
        };

        // Number 70: made from the schedule and discarded, then begun by hand; number 71 the other way around.
        $made = $this->recordOf(Action::INVOICE_DRAFT_CREATED, $draft, 70, null, $values, '2027-05-02 09:00:00');
        $asked = $answer(70, '2027-05-02 09:00:01', '2027-05-02');
        $discarded = $this->recordOf(Action::INVOICE_DRAFT_DISCARDED, $draft, 70, $values, null, '2027-05-03 09:00:00');
        $begun = $this->recordOf(Action::INVOICE_DRAFT_CREATED, $draft, 70, null, $values, '2027-05-04 09:00:00');
        $early = $this->recordOf(Action::INVOICE_DRAFT_CREATED, $draft, 71, null, $values, '2027-05-04 09:00:00');
        $gone = $this->recordOf(Action::INVOICE_DRAFT_DISCARDED, $draft, 71, $values, null, '2027-05-05 09:00:00');
        $late = $this->recordOf(Action::INVOICE_DRAFT_CREATED, $draft, 71, null, $values, '2027-05-06 09:00:00');
        $again = $answer(71, '2027-05-06 09:00:00', '2027-06-02');

        $lines = array_column($this->linesOn($this->historyPage()), 'what', 'id');
        $name = 'Invoice draft for '.DB::table('contacts')->where('id', $contact)->value('name');
        $this->assertSame([
            $again => 'Invoice draft made from the schedule Monthly tuning',
            $gone => "{$name} discarded",
            $early => "{$name} started",
            $begun => "{$name} started",
            $discarded => 'Invoice draft made from the schedule Monthly tuning discarded',
            $asked => 'Invoice draft made from the schedule Monthly tuning',
        ], $lines);
        $this->assertSame([$made], (new Lines)->foldedInto(HistoryEntry::query()->findOrFail($asked))->pluck('id')->all());
        $this->assertSame([$late], (new Lines)->foldedInto(HistoryEntry::query()->findOrFail($again))->pluck('id')->all());
        $this->assertSame($again, (new Lines)->lineOf(HistoryEntry::query()->findOrFail($late))->id);
        $this->assertCount(6, $this->linesOn($this->historyPage(['what' => 'invoices'])), 'the schedule makes invoices, so its answers stand with them');
    }

    public function test_what_people_typed_is_shown_as_they_typed_it_and_never_read_as_a_page(): void
    {
        $name = '<img src=x onerror=alert(1)> & "Sons"';
        $memo = '<script>alert(2)</script> {{ 1 + 1 }}';
        $vendor = $this->named($name);
        $this->recordExpense($this->expenseForm(['contact_id' => $vendor->id, 'memo' => $memo]), 'an odd one');
        $html = $this->historyPage();
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString($name, $this->linesOn($html)[0]['what']);

        $draft = $this->recordOf(Action::DRAFT_CREATED, Action::SUBJECT_DRAFT, 90, null, ['memo' => $memo, 'lines' => []]);
        $html = (string) $this->get(route('history.show', $draft))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'a memo with a script');
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertSame("Journal entry draft started: {$memo}", self::text($this->read($html), '//h1'));
    }

    public function test_names_are_today_s_unless_the_record_holds_one_and_who_is_said_also_of_nobody(): void
    {
        $vendor = $this->named('Oakley Strings');
        $this->recordExpense($this->expenseForm(['contact_id' => $vendor->id]), 'strings');
        $renamed = $this->recordOf(Action::CONTACT_CHANGED, Action::SUBJECT_CONTACT, $vendor->id, ['name' => 'Oakley Strings'], ['name' => 'Oakley and Daughters'], '2027-05-10 12:00:01');
        DB::table('contacts')->where('id', $vendor->id)->update(['name' => 'Oakley and Daughters']);
        DB::table('activity_history')->where('id', $renamed)->update(['user_id' => null]);
        $gone = $this->change('2027-05-10 12:00:02');
        DB::table('activity_history')->where('id', $gone)->update(['user_id' => 77]);

        $lines = $this->linesOn($this->historyPage());
        $this->assertSame(['Someone no longer listed', 'Nobody signed in', User::query()->findOrFail(auth()->id())->name], array_slice(array_column($lines, 'who'), 0, 3));
        $this->assertSame('Contact Oakley Strings renamed to Oakley and Daughters', $lines[1]['what']);
        $this->assertStringContainsString(' to Oakley and Daughters recorded', $lines[2]['what']);
        $this->assertSame('Contact Oakley Strings renamed', self::text($this->read((string) $this->get(route('history.show', $renamed))->getContent()), '//h1'));
    }

    public function test_only_who_may_see_the_books_opens_it(): void
    {
        $record = HistoryEntry::query()->orderBy('id')->value('id');
        $this->actingAs(User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']));
        $this->get('/settings/history')->assertForbidden();
        $this->get("/settings/history/{$record}")->assertForbidden();
        $this->assertStringNotContainsString('/settings/history', (string) $this->get('/settings/appearance')->assertOk()->getContent());

        auth()->logout();
        $this->get('/settings/history')->assertRedirect(route('login'));
        $this->get("/settings/history/{$record}")->assertRedirect(route('login'));
    }

    public function test_the_pages_only_read_and_ask_a_handful_of_questions(): void
    {
        $asked = function (string $address): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($address)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->onlyWhatFollows();
        $this->recordExpense($this->expenseForm(), 'the first');
        $few = $asked('/settings/history');

        for ($i = 1; $i <= 24; $i++) {
            $this->recordExpense($this->expenseForm(['contact_id' => $this->named("Vendor {$i}")->id]), "more {$i}");
        }

        $before = $this->everyRow();
        $this->assertSame($few, $asked('/settings/history'), 'as many questions for 25 lines as for one');
        $line = (int) $this->linesOn($this->historyPage())[3]['id'];
        $this->assertSame([], $this->writesOf(function () use ($line): void {
            $this->get('/settings/history?what=expenses&page=2')->assertOk();
            $this->get("/settings/history/{$line}")->assertOk();
        }));
        $this->assertEquals($before, $this->everyRow());

        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->assertContains($this->{$method}('/settings/history')->getStatusCode(), [404, 405]);
            $this->assertContains($this->{$method}("/settings/history/{$line}")->getStatusCode(), [404, 405]);
        }
    }
}
