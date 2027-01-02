<?php

namespace Tests\Feature\Books;

use App\Http\Controllers\Books\ContactsController;
use App\Models\Contact;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\ReadsBookPages;
use Tests\Support\RecordsExpenses;
use Tests\TestCase;

/**
 * The lines on a contact's page, 50 to a page (mockups/books-0.14, BM404):
 * every one of them on one page and no other, in one order, whatever page is
 * asked for; and the form above them works from any page.
 */
class ContactLinesTest extends TestCase
{
    use AssertsStrictMarkup;
    use ReadsBookPages;
    use RecordsExpenses;
    use RunsOnEngines;

    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->contact = Contact::query()->create(['name' => 'Juniper & Sons Felt', 'is_customer' => false, 'is_vendor' => true]);
    }

    /** Lines that name the contact, three to an entry and five entries to a day, written straight into the tables. The memo is the line's own number. */
    private function write(int $count): void
    {
        $account = $this->accountId('5010');
        $entries = [];
        $lines = [];

        for ($n = 0; $n < $count; $n++) {
            $entry = 90001 + intdiv($n, 3);
            $date = date('Y-m-d', (int) strtotime('2027-01-04') + intdiv($entry - 90001, 5) * 86400);
            $entries[$entry] = ['id' => $entry, 'number' => "J-{$entry}", 'entry_date' => $date, 'kind' => 'journal', 'source_type' => 'journal_draft', 'source_id' => $entry, 'source_event' => 'posted', 'memo' => 'Felt', 'reverses_entry_id' => null, 'posted_at' => '2027-05-10 12:00:00', 'posted_by' => 1, 'fingerprint' => hash('sha256', (string) $entry)];
            // The last line of an entry is written first, so the order is not that of the rows.
            $lines[] = ['id' => 900000 - $n, 'entry_id' => $entry, 'line_no' => $n % 3 + 1, 'account_id' => $account, 'amount_minor' => 100 + $n, 'contact_id' => $this->contact->id, 'memo' => "Line {$n}", 'entry_date' => $date];
        }

        foreach (array_chunk(array_values($entries), 50) as $some) {
            // ledger-write-ok: a test makes many lines at once
            DB::table('ledger_entries')->insert($some);
        }

        foreach (array_chunk(array_reverse($lines), 50) as $some) {
            // ledger-write-ok: a test makes many lines at once
            DB::table('ledger_lines')->insert($some);
        }
    }

    private function page(int|string|null $page = null): string
    {
        $html = (string) $this->get(route('contacts.show', ['contact' => $this->contact] + ($page === null ? [] : ['page' => $page])))->assertOk()->getContent();
        $this->assertStrictMarkup($html, "page {$page}");

        return $html;
    }

    /** @return list<string> the memos on a page */
    private function memos(string $html, int $page, int $pages): array
    {
        return array_column($this->tableRows($html, 'Lines that name Juniper & Sons Felt'.($pages > 1 ? ", page {$page} of {$pages}" : '')), 3);
    }

    public function test_450_lines_are_on_nine_pages_each_once_in_one_order(): void
    {
        $this->write(450);
        $seen = [];

        for ($page = 1; $page <= 9; $page++) {
            $html = $this->page($page);
            $on = $this->memos($html, $page, 9);
            $this->assertCount(ContactsController::LINES_PER_PAGE, $on);
            $this->assertPageSays($html, '450 lines, 50 to a page', sprintf('Lines %d to %d of 450, newest first.', count($seen) + 1, count($seen) + 50), 'You owe');
            $this->assertSame($page > 1, str_contains($html, '>Page '.($page - 1).'</a>'));
            $this->assertSame($page < 9, str_contains($html, '>Page '.($page + 1).'</a>'));
            array_push($seen, ...$on);
        }

        // Newest day first, its last entry first, and an entry's lines as they stand in it.
        $expected = [];

        for ($entry = 149; $entry >= 0; $entry--) {
            array_push($expected, ...array_map(static fn (int $of): string => 'Line '.($entry * 3 + $of), [0, 1, 2]));
        }

        $this->assertSame($expected, $seen);
    }

    public function test_one_page_none_and_the_edges(): void
    {
        $none = $this->page();
        $this->assertPageSays($none, 'No line names Juniper & Sons Felt yet.');
        $this->assertStringNotContainsString('class="pager"', $none);

        $this->write(50);
        $html = $this->page();
        $this->assertCount(50, $this->memos($html, 1, 1));
        $this->assertPageSays($html, '50 lines, newest first');
        $this->assertStringNotContainsString('class="pager"', $html);
    }

    public function test_a_page_past_the_end_is_the_last_and_what_is_not_a_page_is_the_first(): void
    {
        $this->write(51);

        foreach ([3, 999999999] as $past) {
            $this->assertSame(['Line 2'], $this->memos($this->page($past), 2, 2));
        }

        foreach ([0, '-1', 'two', '1.5', '', '99999999999999999999'] as $odd) {
            $this->assertCount(50, $this->memos($this->page($odd), 1, 2), (string) $odd);
        }

        $this->get(route('contacts.show', $this->contact).'?page[]=2')->assertOk()->assertSee('Lines 1 to 50 of 51');
    }

    public function test_the_form_and_the_buttons_work_from_page_two_and_lead_to_the_first(): void
    {
        $this->write(120);
        $html = $this->page(2);
        $show = route('contacts.show', $this->contact);
        $this->assertStringContainsString('action="'.route('contacts.update', $this->contact).'"', $html);
        $this->assertStringContainsString('action="'.route('contacts.retire', $this->contact).'"', $html);

        $this->post(route('contacts.update', $this->contact), ['name' => 'Juniper & Sons Felt', 'vendor' => '1', 'note' => 'Green felt'])->assertRedirect($show);
        $refused = (string) $this->post(route('contacts.update', $this->contact), ['name' => '', 'vendor' => '1'])->assertStatus(422)->getContent();
        $this->assertPageSays($refused, 'The contact wasn\'t saved.', 'Lines 1 to 50 of 120, newest first.');
        $this->assertStringContainsString('href="'.$show.'?page=2#ct-lines"', $refused);

        $this->post(route('contacts.retire', $this->contact))->assertRedirect($show);
        $this->assertPageSays($this->page(2), 'Retired on', 'Lines 51 to 100 of 120');
        $this->post(route('contacts.restore', $this->contact))->assertRedirect($show);
    }

    public function test_a_page_asks_as_little_of_the_database_however_many_lines_there_are(): void
    {
        $this->write(60);
        $asked = 0;
        DB::listen(static function () use (&$asked): void {
            $asked++;
        });
        $this->page(2);
        [$few, $asked] = [$asked, 0];
        $this->page(1);
        $this->assertSame($few, $asked, '50 lines ask for no more than 10');
    }
}
