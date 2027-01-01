<?php

namespace Tests\Feature\Recurring;

use Anvil\Core\SchemaFingerprint;
use App\Bills\BillVoids;
use App\Journal\JournalDrafts;
use App\Recurring\DueList;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\OpensEveryAddress;
use Tests\Support\ReplaysLarkspurBills;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * An install from before recurring documents, with invoices, expenses, a bank
 * and bills in its books, upgrades with every row, file, page and report
 * unchanged, and works as before while there is no schedule.
 *
 * The books are the bills fixture's whole story, through November 30, 2027.
 * The three migrations of schedules, and the four of estimates after them, are
 * rolled back, which leaves the schema of
 * the version before (its committed fingerprint says so), and "php artisan
 * migrate" puts them on, as an upgrade does.
 *
 * What this does NOT show: the books are written by today's services, and the
 * pages drawn by today's code, not by the version before. So a word that 0.12
 * put on an older page is not found by comparing; WORDS_OF_ITS_OWN lists those
 * there are when no schedule has been made. The pages that read the tables of
 * schedules cannot be opened while those are gone, so they are compared with
 * what they said before the tables were taken away, when nothing was in them.
 *
 * Tests\Feature\Bills\UpgradeFromBeforeBillsTest has the same for an install
 * from before bills, which gets the migrations of both.
 */
class UpgradeFromBeforeSchedulesTest extends TestCase
{
    use OpensEveryAddress;
    use ReplaysLarkspurBills;
    use RunsOnEngines;
    use SnapshotsBooks;

    /** database/schema-fingerprint.json as the version before schedules has it. */
    private const FINGERPRINT_BEFORE = '12f2491ea6f6c3114c611e037009aedd6b3f2c8d6dd82368f32801723f154de2';

    /** Every migration since, in the order they run: those of schedules, of estimates and of the seller's phone and email. */
    private const MIGRATIONS = [
        '2026_12_27_100000_create_schedules_tables',
        '2026_12_27_100100_create_schedule_occurrences_table',
        '2026_12_27_100200_add_reverse_on_to_journal_drafts_table',
        '2026_12_28_100000_create_estimates_tables',
        '2026_12_28_100100_create_estimate_drafts_tables',
        '2026_12_28_100200_create_estimate_answers_table',
        '2026_12_29_100000_create_estimate_invoicings_table',
        '2026_12_31_100000_add_seller_phone_and_email_to_issued_documents',
    ];

    /** Every column an upgrade adds to a table that was there; empty in every row. */
    private const NEW_COLUMNS = ['journal_drafts' => ['reverse_on'], 'invoices' => ['seller_phone', 'seller_email'], 'credit_notes' => ['seller_phone', 'seller_email']];

    private const NEW_TABLES = ['estimate_answers', 'estimate_draft_lines', 'estimate_drafts', 'estimate_invoicings', 'estimate_lines', 'estimates', 'schedule_lines', 'schedule_occurrences', 'schedules'];

    /** What these books have nothing to open with: they have no schedule, no estimate, and no receipt on a bill, a credit or a transfer. */
    private const NOTHING_TO_OPEN = ['recurring.schedules.show', 'recurring.schedules.edit', 'recurring.schedules.retire', 'recurring.link', 'recurring.make', 'recurring.skip', 'sales.estimates.show', 'sales.estimates.pdf', 'sales.estimates.answer', 'sales.estimates.copy', 'sales.estimates.drafts.edit', 'sales.estimates.drafts.confirm', 'sales.estimates.drafts.preview', 'expenses.bills.receipt', 'expenses.bills.receipt.remove', 'expenses.bills.credits.receipt', 'expenses.bills.credits.receipt.remove', 'expenses.transfers.receipt', 'expenses.transfers.receipt.remove'];

    /** The pages that read the tables of schedules, or of estimates. */
    private const ASKS_FOR_THE_TABLES = [
        'close.year', 'expenses', 'expenses.bills', 'expenses.bills.show', 'expenses.bills.void', 'expenses.show', 'expenses.void', 'history', 'history.show', 'home', 'journal.entry', 'recurring', 'recurring.schedules', 'sales', 'sales.customer', 'sales.estimates', 'sales.invoice', 'sales.invoice.void',
    ];

    /** The words of schedules an older page has while there is none: "Repeat this" on what can be repeated, "Reverse on" on the journal's form. */
    private const WORDS_OF_ITS_OWN = [
        'journal.entry' => ['repeat this', 'schedule'], 'sales.invoice' => ['repeat this', 'schedule'], 'expenses.show' => ['repeat this', 'schedule'], 'expenses.bills.show' => ['repeat this', 'schedule'],
        'journal.create' => ['reverse on'],
        // The backups' own: "php artisan schedule:run".
        'backups.show' => ['schedule'],
    ];

    public function test_books_with_bills_upgrade_unchanged_and_every_page_says_what_it_said(): void
    {
        $this->replayLarkspurBills();
        $this->assertNoSchedule('the story');
        $this->fillTheAddresses();
        $this->values['bank.import.step file'] = ['none'];
        $addresses = $this->addresses(self::NOTHING_TO_OPEN);
        $were = $this->pages($addresses);

        [$exit, $output] = $this->artisanRun('migrate:rollback', ['--step' => count(self::MIGRATIONS), '--force' => true]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame(self::FINGERPRINT_BEFORE, SchemaFingerprint::hash(SchemaFingerprint::describe(DB::connection())), 'the schema of the version before schedules');
        $columns = $this->columns();
        $rows = $this->everyRow();
        $files = $this->filesKept();
        $without = $this->pages($addresses);

        foreach (['invoices', 'expenses', 'bank_lines', 'bank_matches', 'reconciliations', 'vendor_bills', 'bill_payments', 'vendor_credits', 'receipts', 'journal_drafts', 'activity_history', 'ledger_entries'] as $table) {
            $this->assertNotSame([], $rows[$table], "{$table} holds rows to compare");
        }

        [$exit, $output] = $this->artisanRun('migrate', ['--force' => true]);
        $this->assertSame(0, $exit, $output);
        $this->assertTheSchemaOnlyGained($columns);
        $this->assertEveryRowIsThere($rows);
        $this->assertSame($files, $this->filesKept(), 'the files of the data folder');
        $this->assertNoSchedule('the upgrade');

        $are = $this->pages($addresses);
        $asked = [];
        $words = [];

        foreach ($addresses as $url => $name) {
            $this->assertSame($were[$url], $are[$url], "{$url} ({$name}), as before the tables were taken away");

            if ($without[$url][0] >= 500) {
                $asked[] = $name;
            } else {
                $this->assertSame($without[$url], $are[$url], "{$url} ({$name}), as before the upgrade");
            }

            if (! str_starts_with($name, 'recurring') && ($found = self::wordsOfSchedules($are[$url][1])) !== []) {
                $words[$name] = $found;
            }
        }

        $this->assertEquals(self::WORDS_OF_ITS_OWN, $words, 'what the older pages say of schedules');
        $asked = array_values(array_unique($asked));
        sort($asked);
        $this->assertSame(self::ASKS_FOR_THE_TABLES, $asked, 'every other page, the reports among them, is drawn with the tables gone too');

        // An owner goes on as before: a bill, an expense, an entry and a void answer no date and leave no trace of a schedule.
        $this->travelTo('2027-12-01 12:00:00');
        $bill = $this->billFromTheFixture(['date' => '2027-12-01', 'due_typed' => false, 'vendor' => 'cedar', 'number' => null, 'amount' => 85000, 'memo' => null, 'lines' => [['account' => '6010', 'amount' => 85000, 'memo' => null]]], 'upgraded: rent');
        app(BillVoids::class)->voidBill($bill, '2027-12-01', 'Entered twice', md5('upgraded: void'));
        $entry = app(JournalDrafts::class)->post(app(JournalDrafts::class)->create('2027-12-01', 'An entry', [['account_id' => $this->accountId('6010'), 'amount_minor' => 100], ['account_id' => $this->accountId('1010'), 'amount_minor' => -100]]));
        $this->assertNull($entry->reversedBy);
        $this->assertNoSchedule('the day after the upgrade');

        foreach (['anvil:ledger:check', 'anvil:documents:check'] as $check) {
            [$exit, $output] = $this->artisanRun($check);
            $this->assertSame(0, $exit, $output);
            $this->assertStringNotContainsStringIgnoringCase('schedule', $output);
        }
    }

    /** @return list<string> the words of schedules on a page, but for the menu's line */
    private static function wordsOfSchedules(string $html): array
    {
        $html = (string) preg_replace('~<a\b[^>]*href="[^"]*/recurring"[^>]*>.*?</a>~s', '', $html);
        preg_match_all('/recurring|\bschedule\b|\brepeat this\b|\breverse on\b/i', (string) preg_replace('/<[^>]*>/', ' ', $html), $found);
        $words = array_values(array_unique(array_map(strtolower(...), $found[0])));
        sort($words);

        return $words;
    }

    /** @param array<string, list<string>> $before */
    private function assertTheSchemaOnlyGained(array $before): void
    {
        $after = $this->columns();
        $this->assertSame(self::NEW_TABLES, array_values(array_diff(array_keys($after), array_keys($before))));
        $this->assertSame([], array_diff(array_keys($before), array_keys($after)));

        foreach ($before as $table => $columns) {
            $this->assertSame([...$columns, ...self::NEW_COLUMNS[$table] ?? []], $after[$table], "the columns of {$table}");
        }

        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--check' => true]);
        $this->assertSame(0, $exit, $output);
    }

    /** @param array<string, list<array<string, mixed>>> $before */
    private function assertEveryRowIsThere(array $before): void
    {
        $after = $this->everyRow();
        // The two tables that say what was migrated gain what says so, and keep the rest.
        $this->assertSame(self::MIGRATIONS, array_column(array_splice($after['migrations'], count($before['migrations'])), 'migration'));
        $this->assertCount(1, array_splice($after[SchemaFingerprint::TABLE], count($before[SchemaFingerprint::TABLE])));

        foreach (self::NEW_COLUMNS as $table => $columns) {
            foreach ($after[$table] as $index => $row) {
                $this->assertSame(array_fill_keys($columns, null), array_intersect_key($row, array_flip($columns)), "{$table}: a new column is empty in every row");
                $after[$table][$index] = array_diff_key($row, array_flip($columns));
            }
        }

        foreach ($before as $table => $rows) {
            $this->assertSame($rows, $after[$table], "the rows of {$table}");
        }
    }

    /** @param array<string, string> $addresses @return array<string, array{int, string}> each address's status and what it says, less what is made anew for each visit */
    private function pages(array $addresses): array
    {
        $pages = [];

        foreach (array_keys($addresses) as $url) {
            $response = $this->get($url);
            $content = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
            $pages[$url] = [$response->getStatusCode(), $response->getStatusCode() >= 500 ? '' : $this->lasting($content)];
        }

        return $pages;
    }

    /** A page without the keys its forms are given at each opening. */
    private function lasting(string $content): string
    {
        return (string) preg_replace(['/(name="_token" value=")[^"]*/', '/(name="(?:form_key|request_key|key)[^"]*" value=")[^"]*/'], '$1', $content);
    }

    private function assertNoSchedule(string $after): void
    {
        foreach (self::NEW_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count(), "{$table} after {$after}");
        }

        $this->assertSame(0, DB::table('journal_drafts')->whereNotNull('reverse_on')->count(), "a draft to be reversed after {$after}");
        $this->assertSame([], app(DueList::class)->on('2028-12-31'), "what is due after {$after}");
    }
}
