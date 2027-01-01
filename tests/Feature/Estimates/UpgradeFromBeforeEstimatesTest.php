<?php

namespace Tests\Feature\Estimates;

use Anvil\Core\SchemaFingerprint;
use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateCopies;
use App\Estimates\EstimateDrafts;
use App\Estimates\EstimateReader;
use App\Estimates\Estimates;
use App\Estimates\EstimateState;
use App\Invoicing\Invoices;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\OpensEveryAddress;
use Tests\Support\ReadsEveryReport;
use Tests\Support\ReplaysLarkspurRecurring;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * An install from before estimates, with invoices, expenses, a bank, bills and
 * schedules in its books, upgrades with every row, stored file, page and report
 * unchanged, and an estimate can then be written, issued and invoiced in it.
 *
 * The books are the recurring fixture's whole story, which goes on from every
 * fixture before it. The four migrations of estimates are rolled back, which
 * leaves the schema of the version before (its committed fingerprint says so),
 * and "php artisan migrate" puts them on, as an upgrade does.
 *
 * What this does NOT show: the books are written by today's services, and the
 * pages drawn by today's code, not by the version before. So what 0.13 itself
 * changed on an older page is not found by comparing. It is listed by name, page
 * by page: the words of estimates in WORDS_OF_ITS_OWN, which are looked for on
 * every page, and the rest in CHANGED_BESIDES. The list was made on December 29,
 * 2026 by drawing these pages with the code of the version before too: 813
 * addresses said the same to the letter, and nothing else differed on the
 * others but paths and the ids of PDFs made that moment. The pages that read
 * the tables of estimates cannot be opened while those are gone, so they are
 * compared with what they said before the tables were taken away, when nothing
 * was in them.
 */
class UpgradeFromBeforeEstimatesTest extends TestCase
{
    use OpensEveryAddress;
    use ReadsEveryReport;
    use ReplaysLarkspurRecurring;
    use RunsOnEngines;
    use SnapshotsBooks;

    /** database/schema-fingerprint.json as the version before estimates has it. */
    private const FINGERPRINT_BEFORE = '18674b9de99bdccd333a4b064e9e7983b33b12e2f8e9022b2f100c8cdf51517e';

    /** Every migration since, in the order they run: those of estimates and of the seller's phone and email. */
    private const MIGRATIONS = [
        '2026_12_28_100000_create_estimates_tables',
        '2026_12_28_100100_create_estimate_drafts_tables',
        '2026_12_28_100200_create_estimate_answers_table',
        '2026_12_29_100000_create_estimate_invoicings_table',
        '2026_12_31_100000_add_seller_phone_and_email_to_issued_documents',
    ];

    /** Every column an upgrade adds to a table that was there; empty in every row. */
    private const NEW_COLUMNS = ['invoices' => ['seller_phone', 'seller_email'], 'credit_notes' => ['seller_phone', 'seller_email']];

    private const NEW_TABLES = ['estimate_answers', 'estimate_draft_lines', 'estimate_drafts', 'estimate_invoicings', 'estimate_lines', 'estimates'];

    /** What these books have nothing to open with: they have no estimate, and no receipt on a bill, a credit or a transfer. */
    private const NOTHING_TO_OPEN = [
        'sales.estimates.show', 'sales.estimates.pdf', 'sales.estimates.answer', 'sales.estimates.copy', 'sales.estimates.drafts.edit', 'sales.estimates.drafts.confirm', 'sales.estimates.drafts.preview',
        'expenses.bills.receipt', 'expenses.bills.receipt.remove', 'expenses.bills.credits.receipt', 'expenses.bills.credits.receipt.remove', 'expenses.transfers.receipt', 'expenses.transfers.receipt.remove',
    ];

    /** The pages that read the tables of estimates. */
    private const ASKS_FOR_THE_TABLES = ['history', 'history.show', 'sales.customer', 'sales.estimates'];

    /** Every word of estimates an older page has while there is none. The menu of Sales has the tab "Estimates" on each of its pages, which is asserted by itself. */
    private const WORDS_OF_ITS_OWN = [
        'branding.edit' => ['Printed under the address on invoices, credit notes and estimates issued from now on, and on statements.'],
        'contacts.create' => ['A customer, a vendor, or both. Neither, for someone who has not bought or sold anything yet.'],
        'contacts.show' => ['A customer, a vendor, or both. Neither, for someone who has not bought or sold anything yet.'],
        'history' => ['Estimates'],
        'sales.customer' => ['New estimate'],
        'sales.customers.edit' => ['Up to 200 characters, printed on every estimate and invoice to them. The taxable lines of their invoices are reported as exempt sales.'],
    ];

    /** The one line more that every page with the tabs of Sales has. */
    private const TAB = '~<li>\s*<a href="[^"]*/sales/estimates"\s*>\s*Estimates\s*</a>\s*</li>~';

    /** What else 0.13 changed on an older page: "Add a customer" always makes a customer (R235), and a line's description wraps. What the page and the form of a contact who is not a customer say of sales tax (R236) is ExemptContactsTest's: customers are opened here too. */
    private const CHANGED_BESIDES = [
        'sales.customers.create' => ['Added here, they are always a customer. Tick Vendor too if you also buy from them.', 'name="customer" value="1" checked disabled>'],
        'sales.drafts.create' => ['<textarea id="d1-desc" name="lines[1][description]" rows="1" maxlength="2000"'],
    ];

    public function test_books_with_schedules_upgrade_unchanged_and_an_estimate_can_be_issued_in_them(): void
    {
        $this->replayLarkspurRecurring();
        $this->assertNoEstimate('the story');
        $this->fillTheAddresses();
        $this->values['bank.import.step file'] = ['none'];
        $addresses = $this->addresses(self::NOTHING_TO_OPEN);
        $were = $this->pages(array_intersect($addresses, self::ASKS_FOR_THE_TABLES));

        [$exit, $output] = $this->artisanRun('migrate:rollback', ['--step' => count(self::MIGRATIONS), '--force' => true]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame(self::FINGERPRINT_BEFORE, SchemaFingerprint::hash(SchemaFingerprint::describe(DB::connection())), 'the schema of the version before estimates');
        $columns = $this->columns();
        $rows = $this->everyRow();
        $files = $this->filesKept();
        $reports = $this->reports();
        $without = $this->pages($addresses);

        foreach (['invoices', 'credit_notes', 'expenses', 'bank_lines', 'bank_matches', 'reconciliations', 'vendor_bills', 'bill_payments', 'vendor_credits', 'receipts', 'schedules', 'schedule_occurrences', 'journal_drafts', 'activity_history', 'ledger_entries'] as $table) {
            $this->assertNotSame([], $rows[$table], "{$table} holds rows to compare");
        }

        [$exit, $output] = $this->artisanRun('migrate', ['--force' => true]);
        $this->assertSame(0, $exit, $output);
        $this->assertTheSchemaOnlyGained($columns);
        $this->assertEveryRowIsThere($rows);
        $this->assertSame($files, $this->filesKept(), 'the stored documents and every other file of the data folder');
        $this->assertSame($reports, $this->reports(), 'every report');
        $this->assertNoEstimate('the upgrade');

        $are = $this->pages($addresses);
        [$asked, $words] = [[], []];

        foreach ($addresses as $url => $name) {
            if ($without[$url][0] >= 500) {
                $asked[] = $name;
                $this->assertSame($were[$url] ?? "say in ASKS_FOR_THE_TABLES that {$name} reads them", $are[$url], "{$url} ({$name}), as before the tables were taken away");
            } else {
                $this->assertSame($without[$url], $are[$url], "{$url} ({$name}), as before the upgrade");
            }

            if (in_array($name, ['sales', 'sales.customers', 'sales.receivables', 'sales.items', 'sales.tax'], true)) {
                $this->assertSame(1, preg_match_all(self::TAB, $are[$url][1]), "{$name} has the tab once");
            }

            foreach (self::CHANGED_BESIDES[$name] ?? [] as $changed) {
                $this->assertStringContainsString($changed, $are[$url][1], $name);
            }

            if (! str_starts_with($name, 'sales.estimates') && ($found = self::wordsOfEstimates($are[$url][1])) !== []) {
                $words[$name] = array_values(array_unique([...$words[$name] ?? [], ...$found]));
            }
        }

        ksort($words);
        $this->assertSame(self::WORDS_OF_ITS_OWN, $words, 'what the older pages say of estimates');
        $asked = array_values(array_unique($asked));
        sort($asked);
        $this->assertSame(self::ASKS_FOR_THE_TABLES, $asked, 'every other page, the reports among them, is drawn with the tables gone too');

        foreach (['anvil:ledger:check', 'anvil:documents:check'] as $check) {
            [$exit, $output] = $this->artisanRun($check);
            $this->assertSame(0, $exit, $output);
            $this->assertStringNotContainsStringIgnoringCase('estimate', $output);
        }

        $this->assertAnEstimateWorksHere();
    }

    /** An estimate written, issued, answered and invoiced in the upgraded books. */
    private function assertAnEstimateWorksHere(): void
    {
        $this->travelTo('2028-03-01 12:00:00');
        $reports = $this->reports();
        $draft = app(EstimateDrafts::class)->create(['contact_id' => $this->customerIds['pinecrest'], 'estimate_date' => '2028-03-01', 'lines' => [['description' => 'New strings', 'quantity' => '1', 'unit_price_minor' => 48000, 'account_id' => $this->accountId('4020')]]]);
        $estimate = app(Estimates::class)->issue($draft);
        app(EstimateAnswers::class)->record($estimate, ['answer' => 'accepted', 'date' => '2028-03-01'], md5('upgraded: answer'));
        $copied = app(EstimateCopies::class)->toInvoiceDraft($estimate, [1], false, md5('upgraded: copy'));
        $this->assertSame(['EST-0001', EstimateState::Accepted, 0], [$estimate->number, ($reading = app(EstimateReader::class)->of($estimate))->state, $reading->rest()]);
        $this->assertSame($reports, $this->reports(), 'no report changed');
        $this->get(route('sales.estimates.show', $estimate))->assertOk();
        app(Invoices::class)->issue($copied);
        $this->assertNotSame($reports, $this->reports());

        foreach (['anvil:ledger:check', 'anvil:documents:check'] as $check) {
            [$exit, $output] = $this->artisanRun($check);
            $this->assertSame(0, $exit, $output);
        }
    }

    /** @return array<string, mixed> */
    private function reports(): array
    {
        return $this->everyReport('2027-01-01', '2028-12-31', '2028-03-01');
    }

    /** @return list<string> the sentences and words of estimates on a page, but for the tab of Sales */
    private static function wordsOfEstimates(string $html): array
    {
        $html = (string) preg_replace('~<a\b[^>]*href="[^"]*/sales/estimates"[^>]*>\s*Estimates\s*</a>~', '', $html);
        $texts = array_map(static fn (string $text): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode($text))), (array) preg_split('/<[^>]*>/', $html));

        return array_values(array_unique(array_filter($texts, static fn (string $text): bool => preg_match('/\bestimates?\b|^.{0,200}\bneither\b/i', $text) === 1)));
    }

    /** @param array<string, list<string>> $before */
    private function assertTheSchemaOnlyGained(array $before): void
    {
        $after = $this->columns();
        $this->assertSame(self::NEW_TABLES, array_values(array_diff(array_keys($after), array_keys($before))));

        foreach ($before as $table => $columns) {
            $this->assertSame([...$columns, ...self::NEW_COLUMNS[$table] ?? []], $after[$table] ?? [], "the columns of {$table}");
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
            $pages[$url] = [$response->getStatusCode(), $response->getStatusCode() >= 500 ? '' : (string) preg_replace(['/(name="_token" value=")[^"]*/', '/(name="(?:form_key|request_key|key)[^"]*" value=")[^"]*/'], '$1', $content)];
        }

        return $pages;
    }

    private function assertNoEstimate(string $after): void
    {
        foreach (self::NEW_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count(), "{$table} after {$after}");
        }
    }
}
