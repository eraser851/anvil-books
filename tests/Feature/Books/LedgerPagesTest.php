<?php

namespace Tests\Feature\Books;

use App\Ledger\Lock;
use App\Ledger\Reversal;
use App\Models\Contact;
use App\Models\JournalDraft;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LockChange;
use App\Opening\OpeningBalances;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * The ledger's pages and every state the approved mockups draw
 * (mockups/books-0.6), with the refusals in their words: the journal and a
 * new entry (with and without the page script: "Add a line", "Remove line",
 * "Update totals"), posting once on a double submit, a draft changed
 * elsewhere, the posted entry and its reversal, the chart of accounts and its
 * CSV, the contacts, the opening balances, and closing and reopening.
 */
class LedgerPagesTest extends TestCase
{
    use ReadsBookPages;
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    private function on(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse($day.' 12:00:00', 'UTC'));
    }

    /** The owner, the fixture's chart and contacts, and its opening entry. */
    private function books(bool $chartLoaded = false): void
    {
        $this->on('2026-01-01');
        $this->signInTheOwner();

        if (! $chartLoaded) {
            $this->loadTheLarkspurChart();
        }

        $this->on('2026-01-01');
        $opening = self::larkspurYear()['entries'][0];
        app(OpeningBalances::class)->enter($opening['date'], $this->larkspurLines($opening['lines']), $opening['memo']);
    }

    /** @param list<array{0: string, 1: string, 2: string, 3?: string}> $lines code, debit, credit, contact key @return array<int, array<string, string>> */
    private function lines(array $lines): array
    {
        $rows = [];

        foreach ($lines as $i => $line) {
            $rows[$i + 1] = ['account' => (string) ($this->accountIds[$line[0]] ?? ''), 'debit' => $line[1], 'credit' => $line[2], 'contact' => isset($line[3]) ? (string) $this->contactIds[$line[3]] : '', 'memo' => ''];
        }

        return $rows;
    }

    /** @param array<string, mixed> $fields */
    private function entry(array $fields): TestResponse
    {
        return $this->post(route('journal.store'), $fields + ['form_key' => (string) Str::uuid(), 'date' => '2026-01-20', 'memo' => 'Office paper']);
    }

    public function test_the_journal_before_anything_is_posted_and_with_entries(): void
    {
        $this->on('2026-01-05');
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();

        $this->assertPageSays((string) $this->get(route('journal'))->assertOk()->getContent(), 'No entries yet');
        $this->assertPageSays((string) $this->get(route('journal.drafts'))->assertOk()->getContent(), 'No drafts');

        $this->books(true);
        $this->on('2026-01-20');
        $this->entry(['lines' => $this->lines([['6050', '25.00', ''], ['1010', '', '25.00']]), 'action' => 'post'])->assertRedirect();

        $html = (string) $this->get(route('journal'))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'journal');
        $this->assertPageSays($html, 'OB-0001', 'J-0001', 'Office paper');

        $html = (string) $this->get(route('journal', ['from' => '2026-01-02', 'to' => '2026-01-31']))->assertOk()->getContent();
        $this->assertPageSays($html, 'J-0001');
        $this->assertStringNotContainsString('>OB-0001<', $html);
        $this->assertStringContainsString('text/csv', (string) $this->get(route('journal.export', ['from' => '2026-01-01', 'to' => '2026-01-31']))->assertOk()->headers->get('Content-Type'));
    }

    public function test_a_new_entry_works_without_the_page_script(): void
    {
        $this->books();
        $this->on('2026-01-20');

        $html = (string) $this->get(route('journal.create'))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'new entry');
        $this->assertSame(2, substr_count($html, 'data-line>'), 'a new entry starts with two lines');
        $this->assertStringContainsString('data-update-totals', $html);

        // "Add a line": the form comes back with one more line and what was typed, and nothing is saved.
        $lines = $this->lines([['6050', '25.00', ''], ['1010', '', '24.00']]);
        $html = (string) $this->entry(['lines' => $lines, 'action' => 'add'])->assertOk()->getContent();
        $this->assertSame(3, substr_count($html, 'data-line>'));
        $this->assertStringContainsString('value="25.00"', $html);
        $this->assertSame(0, JournalDraft::query()->count());

        // "Update totals" says where the lines stand.
        $this->assertPageSays((string) $this->entry(['lines' => $lines, 'action' => 'totals'])->assertOk()->getContent(), 'Out of balance by $1.00: debits are more than credits.');

        // "Remove line 2" takes that line out.
        $html = (string) $this->entry(['lines' => $this->lines([['6050', '25.00', ''], ['6040', '3.00', ''], ['1010', '', '28.00']]), 'remove' => '2'])->assertOk()->getContent();
        $this->assertStringNotContainsString('value="3.00"', $html);
        $this->assertStringContainsString('value="28.00"', $html);
        $this->assertSame(0, JournalDraft::query()->count());
    }

    public function test_every_refusal_of_a_new_entry_is_worded_as_the_mockups_word_it(): void
    {
        $this->books();
        $this->on('2026-02-10');

        $html = (string) $this->entry(['lines' => $this->lines([['6050', '25.00', ''], ['1010', '', '24.00']]), 'action' => 'post'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, "This entry wasn't posted.", "The lines don't balance: debits are \$25.00 and credits \$24.00, a difference of \$1.00.", 'Debits and credits differ by $1.00.');
        $this->assertMatchesRegularExpression('~<tr\s+class="bad"\s+data-line>~', $html);
        $this->assertStringContainsString('aria-invalid="true"', $html);
        $this->assertStrictMarkup($html, 'unbalanced');

        $html = (string) $this->entry(['lines' => $this->lines([['6050', '12.00', ''], ['2100', '', '12.00']]), 'action' => 'post'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'Line 2 is on 2100 Accounts payable and names no vendor. Choose the vendor.', 'A line on 2100 Accounts payable needs a contact: choose the vendor.');

        $html = (string) $this->entry(['lines' => $this->lines([['6110', '12.00', ''], ['1010', '', '12.00']]), 'action' => 'post'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, '6110 Trade show fees was retired on February 1, 2026. Choose another account.', 'Retired on February 1, 2026. A retired account takes no new lines.');

        $html = (string) $this->entry(['lines' => $this->lines([['6050', 'twelve', ''], ['1010', '', '12.00']]), 'action' => 'post'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, "This entry wasn't posted.");
        $this->assertSame(3, JournalDraft::query()->count(), 'a line that is not an amount is refused before anything is saved');

        app(Lock::class)->close('2026-01-31');
        $html = (string) $this->entry(['date' => '2026-01-20', 'lines' => $this->lines([['6050', '12.00', ''], ['1010', '', '12.00']]), 'action' => 'post'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The books are closed through January 31, 2026.', 'Reopen the books');
        $this->assertSame(1, LedgerEntry::query()->count());
    }

    public function test_a_double_submit_posts_once_and_a_draft_changed_elsewhere_is_not_overwritten(): void
    {
        $this->books();
        $this->on('2026-01-20');
        $key = (string) Str::uuid();
        $fields = ['form_key' => $key, 'date' => '2026-01-20', 'memo' => 'Office paper', 'lines' => $this->lines([['6050', '25.00', ''], ['1010', '', '25.00']]), 'action' => 'post'];

        $first = $this->post(route('journal.store'), $fields)->assertRedirect();
        $this->assertSame(1, JournalDraft::query()->where('form_key', $key)->count());
        // The second click arrives with nothing in its session, as a request that ran at the same
        // moment as the first would: the draft is found by the form's key in the database.
        $this->flushSession();
        $this->post(route('journal.store'), $fields)->assertRedirect($first->headers->get('Location'))->assertSessionHas('status', 'This was posted already, as J-0001. Nothing new was posted.');
        $this->assertSame(2, LedgerEntry::query()->count());
        $this->assertSame(1, JournalDraft::query()->where('form_key', $key)->count());

        // Save a draft, change it elsewhere, then send the old form.
        $this->post(route('journal.store'), ['form_key' => (string) Str::uuid(), 'date' => '2026-01-21', 'memo' => 'Stamps', 'lines' => $this->lines([['6050', '5.00', ''], ['1010', '', '5.00']]), 'action' => 'save'])
            ->assertRedirect()->assertSessionHas('status', 'Draft saved. It is not in the books until you post it.');
        $draft = JournalDraft::query()->whereNull('posted_entry_id')->firstOrFail();
        $this->post(route('journal.update', $draft), ['version' => $draft->version, 'date' => '2026-01-21', 'memo' => 'Stamps, changed', 'lines' => $this->lines([['6050', '6.00', ''], ['1010', '', '6.00']]), 'action' => 'save'])->assertRedirect();
        $this->post(route('journal.update', $draft), ['version' => $draft->version, 'date' => '2026-01-21', 'memo' => 'Stamps, old', 'lines' => $this->lines([['6050', '7.00', ''], ['1010', '', '7.00']]), 'action' => 'post'])->assertStatus(409);
        $this->assertSame('Stamps, changed', $draft->fresh()->memo);
        $this->assertSame(2, LedgerEntry::query()->count());

        $this->assertPageSays((string) $this->get(route('journal.drafts'))->assertOk()->getContent(), '1 draft', 'Stamps, changed', 'Balanced');
        $this->get(route('journal.edit', $draft))->assertOk()->assertSee('Discard draft');
        $this->post(route('journal.update', $draft->fresh()), ['version' => $draft->fresh()->version, 'action' => 'discard'])->assertRedirect(route('journal.drafts'));
        $this->assertSame(0, JournalDraft::query()->whereNull('posted_entry_id')->count());
    }

    public function test_a_posted_entry_its_reversal_and_a_copy(): void
    {
        $this->books();
        $this->on('2026-03-20');
        $this->entry(['date' => '2026-03-20', 'memo' => 'Directory listing', 'lines' => $this->lines([['6050', '120.00', ''], ['2010', '', '120.00']]), 'action' => 'post'])->assertRedirect();
        $entry = LedgerEntry::query()->where('number', 'J-0001')->firstOrFail();

        $html = (string) $this->get(route('journal.entry', $entry))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'posted entry');
        $this->assertPageSays($html, 'J-0001', 'Directory listing', 'Posted', '120.00');

        $this->on('2026-04-24');
        app(Lock::class)->close('2026-03-31');
        $html = (string) $this->post(route('journal.reverse.store', $entry), ['date' => '2026-03-25', 'memo' => ''])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'Nothing was reversed.', 'The books are closed through March 31, 2026. Date the reversal after March 31, 2026.');

        $this->post(route('journal.reverse.store', $entry), ['date' => '2026-04-24', 'memo' => '', 'copy' => '1'])
            ->assertRedirect()
            ->assertSessionHas('status', 'J-0001 was reversed by J-0002. Its lines are copied here as they were: correct them, then post.');
        $reversal = LedgerEntry::query()->where('number', 'J-0002')->firstOrFail();
        $this->assertSame($entry->id, $reversal->reverses_entry_id);
        $this->assertSame('Reverses J-0001', $reversal->memo);
        $this->assertSame(1, JournalDraft::query()->where('copied_from_entry_id', $entry->id)->count());

        $this->assertPageSays((string) $this->get(route('journal.entry', $entry))->getContent(), 'Reversed by J-0002 on April 24, 2026');
        $this->assertPageSays((string) $this->get(route('journal.entry', $reversal))->getContent(), 'A reversal.', 'Every line of J-0001 turned around');
        $this->get(route('journal.reverse', $entry))->assertRedirect(route('journal.entry', $entry));
        $this->post(route('journal.reverse.store', $entry), ['date' => '2026-04-24', 'memo' => '', 'copy' => '1'])->assertRedirect();
        $this->assertSame(3, LedgerEntry::query()->count(), 'a reversal retried posts nothing new');
        $this->assertSame(1, JournalDraft::query()->where('copied_from_entry_id', $entry->id)->count(), 'nor a second copy');
    }

    public function test_the_chart_of_accounts_and_its_refusals(): void
    {
        $this->on('2026-01-05');
        $this->signInTheOwner();
        $this->assertPageSays((string) $this->get(route('accounts'))->assertOk()->getContent(), 'No accounts yet');

        $this->books();
        $this->on('2027-01-31');
        $html = (string) $this->get(route('accounts'))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'accounts');
        $this->assertPageSays($html, '1010', 'Checking', '18,240.55', 'Retired');

        $html = (string) $this->post(route('accounts.store'), ['code' => '6050', 'name' => 'Postage', 'subtype' => 'expense', 'description' => ''])->assertStatus(422)->getContent();
        $this->assertPageSays($html, "The account wasn't saved.", 'Code 6050 is already 6050 Office supplies. Each code is used once.');

        $this->post(route('accounts.store'), ['code' => '6090', 'name' => 'Postage', 'subtype' => 'expense', 'description' => ''])->assertRedirect();
        $postage = LedgerAccount::query()->where('code', '6090')->firstOrFail();
        $this->assertSame('expense', $postage->type);

        // An account with lines keeps its type; the form shows it, read-only.
        $this->assertPageSays((string) $this->get(route('accounts.edit', $this->accountIds['1020']))->assertOk()->getContent(), 'Savings');
        $html = (string) $this->post(route('accounts.retire', $this->accountIds['1020']))->assertStatus(422)->getContent();
        $this->assertPageSays($html, "Savings wasn't retired. It has a balance of \$10,000.00 on January 31, 2027. Move the balance to another account with a journal entry, then retire it.");

        $this->post(route('accounts.retire', $postage))->assertRedirect();
        $this->assertNotNull($postage->fresh()->retired_at);
        $this->post(route('accounts.restore', $postage))->assertRedirect();
        $this->assertNull($postage->fresh()->retired_at);

        $csv = (string) $this->get(route('accounts.export'))->assertOk()->getContent();
        $this->assertStringContainsString('1010', $csv);
        $this->assertStringContainsString('Checking', $csv);
    }

    public function test_the_chart_csv_import_previews_refused_rows_and_imports_only_when_ready(): void
    {
        $this->books();
        $this->get(route('accounts.import'))->assertOk();
        $header = "code,name,type,subtype,role,description,contra,retired_on\n";

        $bad = UploadedFile::fake()->createWithContent('chart.csv', $header."6091,Courier,expense,expense,,,,\n6092,,expense,expense,,,,\n");
        $html = (string) $this->post(route('accounts.import.preview'), ['file' => $bad])->assertStatus(422)->getContent();
        $this->assertPageSays($html, '1 row needs fixing.', 'Refused', 'Ready');
        $this->post(route('accounts.import.confirm'))->assertStatus(422);
        $this->assertFalse(LedgerAccount::query()->where('code', '6091')->exists());

        $good = UploadedFile::fake()->createWithContent('chart.csv', $header."6091,Courier,expense,expense,,,,\n");
        $this->post(route('accounts.import.preview'), ['file' => $good])->assertOk();
        $this->post(route('accounts.import.confirm'))->assertRedirect(route('accounts'));
        $this->assertTrue(LedgerAccount::query()->where('code', '6091')->exists());
    }

    public function test_contacts_and_their_refusal(): void
    {
        $this->on('2026-01-05');
        $this->signInTheOwner();
        $this->assertPageSays((string) $this->get(route('contacts'))->assertOk()->getContent(), 'No contacts yet');

        $html = (string) $this->post(route('contacts.store'), ['name' => ''])->assertStatus(422)->getContent();
        $this->assertPageSays($html, "The contact wasn't saved.", 'Give the contact a name.');
        $this->assertStrictMarkup($html, 'contact refused');

        // Neither a customer nor a vendor: someone asked for an estimate.
        $this->post(route('contacts.store'), ['name' => 'Oxbrindle Town Hall'])->assertRedirect();
        $neither = Contact::query()->where('name', 'Oxbrindle Town Hall')->sole();
        $this->assertSame([false, false], [$neither->is_customer, $neither->is_vendor]);
        $html = (string) $this->get(route('contacts.show', $neither))->assertOk()->getContent();
        $this->assertPageSays($html, 'A customer, a vendor, or both. Neither, for someone who has not bought or sold anything yet.');
        $this->assertStrictMarkup($html, 'a contact of neither kind');
        $this->assertPageSays((string) $this->get(route('contacts'))->assertOk()->getContent(), 'Oxbrindle Town Hall');

        $this->post(route('contacts.store'), ['name' => 'Brightwater Mutual', 'vendor' => '1'])->assertRedirect();
        $contact = Contact::query()->where('name', 'Brightwater Mutual')->firstOrFail();
        $this->post(route('contacts.update', $contact), ['name' => 'Brightwater Mutual Insurance', 'vendor' => '1'])->assertRedirect();
        $this->assertSame('Brightwater Mutual Insurance', $contact->fresh()->name);
        $this->post(route('contacts.retire', $contact))->assertRedirect();
        $this->assertNotNull($contact->fresh()->retired_at);
        $this->post(route('contacts.restore', $contact))->assertRedirect();

        $this->books();
        $this->on('2026-01-10');
        $html = (string) $this->get(route('contacts.show', $this->contactIds['westbrook']))->assertOk()->getContent();
        $this->assertPageSays($html, 'Westbrook Community Choir', 'Owes you', '2,150.00', 'OB-0001');
        $this->assertPageSays((string) $this->get(route('contacts'))->getContent(), 'Westbrook Community Choir', '2,150.00');
    }

    public function test_opening_balances_posted_and_the_correction_rule(): void
    {
        $this->books();
        $this->on('2026-01-10');
        $html = (string) $this->get(route('opening'))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'opening posted');
        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(route('accounts'), '~').'"\s+aria-current="page"~', $html, 'Accounts is the current destination on the opening balances');
        $this->assertPageSays($html, 'OB-0001: Opening balances moved in from the spreadsheet', 'Debits and credits 44,255.55 each', 'Correct the opening balances');
        $this->get(route('opening.form'))->assertOk()->assertSee('Post the corrected entry');
        $this->get(route('opening.import'))->assertRedirect(route('opening'));

        $this->on('2026-02-10');
        app(Lock::class)->close('2026-01-31');
        $this->assertPageSays((string) $this->get(route('opening'))->getContent(), 'is in closed books', 'Correct an opening balance with an ordinary journal entry');
        $this->get(route('opening.form'))->assertRedirect(route('opening'));
    }

    public function test_opening_balances_from_a_trial_balance_csv(): void
    {
        $this->on('2026-01-01');
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
        $this->assertPageSays((string) $this->get(route('opening'))->assertOk()->getContent(), 'What a start date is', 'Import a CSV file');

        $file = "account,debit,credit,contact,memo\n1010,18240.55,,,\n1200,2150.00,,,\n3010,,20390.55,,\n";
        $html = (string) $this->post(route('opening.import.preview'), ['date' => '2026-01-01', 'file' => UploadedFile::fake()->createWithContent('tb.csv', $file)])->assertStatus(422)->getContent();
        $this->assertPageSays($html, '1 row needs fixing.', 'Row 3 is on 1200 Accounts receivable and names no customer.', 'Nothing posts until every row is matched.', '3 rows read, 2 matched', 'The file as read');
        $this->assertStrictMarkup($html, 'opening csv');

        $file = "account,debit,credit,contact,memo\n1010,18240.55,,,\nAccounts receivable,2150.00,,Westbrook Community Choir,\n3010,,20390.55,,\n";
        $this->post(route('opening.import.preview'), ['date' => '2026-01-01', 'file' => UploadedFile::fake()->createWithContent('tb.csv', $file)])->assertOk()->assertSee('Every row is matched.');
        $this->post(route('opening.import.confirm'))->assertRedirect(route('opening'));
        $this->assertSame(1, LedgerEntry::query()->where('kind', 'opening')->count());
    }

    public function test_closing_reopening_and_the_year(): void
    {
        $this->books();
        $this->on('2026-04-14');
        $html = (string) $this->get(route('close'))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'close empty');
        $this->assertPageSays($html, 'Nothing closed yet', 'Every date is open.');
        $this->assertMatchesRegularExpression('~<option value="2026-01-31" ?>January 31, 2026</option>~', $html);

        $this->post(route('close.store'), ['through' => '2026-03-31'])->assertRedirect(route('close'))->assertSessionHas('status', 'The books are closed through March 31, 2026.');
        $this->post(route('close.store'), ['through' => '2026-02-28'])->assertRedirect(route('close'))->assertSessionHas('refused');

        $html = (string) $this->get(route('close.reopen'))->assertOk()->getContent();
        $this->assertPageSays($html, 'The books are closed through March 31, 2026.', 'Reopen to February 28, 2026');
        $html = (string) $this->post(route('close.reopen.store'), ['through' => '2026-02-28', 'reason' => ''])->assertStatus(422)->getContent();
        $this->assertPageSays($html, "The books weren't reopened.", 'Give a reason for reopening. It is kept with the change.');
        $this->assertStringContainsString('aria-describedby="ro-reason-error"', $html);
        $this->assertSame('2026-03-31', app(Lock::class)->closedThrough());

        $this->post(route('close.reopen.store'), ['through' => '2026-02-28', 'reason' => 'A March bill arrived late.'])->assertRedirect(route('close'));
        $this->assertSame('2026-02-28', app(Lock::class)->closedThrough());
        $this->assertPageSays((string) $this->get(route('close'))->getContent(), 'Reopened', 'A March bill arrived late.');

        // The year: its checklist passes in January 2027, and closing it locks December 31.
        $this->on('2027-01-12');
        $html = (string) $this->get(route('close.year', 2026))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'year close');
        $this->assertPageSays($html, 'The trial balance balances', 'None.', 'The opening entry exists', 'Close 2026 through December 31, 2026');
        $this->post(route('close.year.store', 2026))->assertRedirect(route('close'));
        $this->assertSame('2026-12-31', app(Lock::class)->closedThrough());
        $this->assertSame(LockChange::YEAR_CLOSE, LockChange::query()->orderByDesc('id')->value('kind'));
        $this->assertPageSays((string) $this->get(route('close'))->getContent(), 'Year closed 2026, after the checklist', '2026 closed; 2027 open');
    }

    public function test_settings_show_the_ledger_check_and_the_books_start_date(): void
    {
        $this->books();
        $this->on('2026-01-10');
        $this->assertPageSays((string) $this->get(route('about.show'))->assertOk()->getContent(), 'Checks of your books', 'The ledger check has not been run here yet.', 'Check the ledger now');
        $this->post(route('ledger.check'))->assertRedirect(route('about.show').'#ledger-check');
        $this->assertPageSays((string) $this->get(route('about.show'))->getContent(), 'The ledger check passed.', 'Passed', 'Debits 44,255.55 = credits 44,255.55');

        $html = (string) $this->get(route('general.edit'))->assertOk()->getContent();
        $this->assertPageSays($html, "Books' start date", 'January 1, 2026, the opening entry (OB-0001)');
        $this->assertStringNotContainsString('Owner only', $html, 'the whole page is the owner\'s, so no badge says it');
    }

    public function test_home_shows_figures_once_entries_are_posted(): void
    {
        $this->replayTheLarkspurYear();
        $this->on('2027-01-31');
        $html = (string) $this->get(route('home'))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'home');
        $this->assertPageSays($html, 'Where the books stand on January 31, 2027.', 'Closed through December 31, 2026', 'Checking $4,702.43Account 1010', 'Owed to you $2,119.80', 'You owe $522.70', 'Latest entries', 'J-0111');
        $this->assertStringNotContainsString('Start your books', $html);
        $this->assertStringNotContainsString('Entries dated', $html, 'a count of entries gives nothing to act on');

        // Each figure leads to who: two places, not one report for both.
        $owes = route('reports.by-contact').'#bc-rec';
        $this->assertStringContainsString('href="'.$owes.'">Who owes you</a>', $html);
        $this->assertStringContainsString('href="'.route('expenses.vendors').'">What each vendor is owed</a>', $html);
        $this->assertPageSays((string) $this->get($owes)->assertOk()->assertSee('id="bc-rec"', false)->getContent(), 'Total, 1200 Accounts receivable 2,119.80');
        $owed = array_map(static fn (array $row): int => (int) str_replace([',', '.'], '', $row[4]), $this->tableRows((string) $this->get(route('expenses.vendors'))->assertOk()->getContent(), 'and payables owed'));
        $this->assertSame(52270, array_sum($owed), 'what each vendor is owed adds up to the figure');
    }

    public function test_a_reversal_through_the_service_shows_on_the_journal_list(): void
    {
        $this->books();
        $this->on('2026-01-20');
        $this->entry(['lines' => $this->lines([['6050', '25.00', ''], ['1010', '', '25.00']]), 'action' => 'post'])->assertRedirect();
        app(Reversal::class)->reverse(LedgerEntry::query()->where('number', 'J-0001')->firstOrFail(), '2026-01-21');
        $this->assertPageSays((string) $this->get(route('journal', ['from' => '2026-01-01', 'to' => '2026-01-31']))->getContent(), 'Reversed by J-0002', 'Reverses J-0001');
    }
}
