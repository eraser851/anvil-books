<?php

namespace Tests\Feature\Invoicing;

use Anvil\Core\SchemaFingerprint;
use Anvil\Platform\Branding;
use Anvil\Platform\SettingsStore;
use App\Invoicing\InvoicePdfs;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysLarkspurEstimates;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * Every document issued before the business's phone and email were printed is the same after the
 * upgrade, to the byte, and is never made again (the plan for 0.14, "Done when"): the books of the
 * estimates fixture, with the columns taken away, upgraded by "php artisan migrate", and then a
 * phone, an email and a new note to pay by set through the pages.
 *
 * What this does NOT show: the PDFs "from before" are made by today's code with no phone and no
 * email, not by the version before. That those two are the same was shown once, on December 31,
 * 2026, by making every PDF of these books with both.
 */
class UpgradeFromBeforeSellerContactTest extends TestCase
{
    use ReplaysLarkspurEstimates;
    use RunsOnEngines;
    use SnapshotsBooks;

    /** database/schema-fingerprint.json as the version before has it. */
    private const FINGERPRINT_BEFORE = 'eed4ee83844dbdfc3052e60217fe12ef241ef5dab080c3ab6ad658e35043d4a8';

    private const MIGRATION = '2026_12_31_100000_add_seller_phone_and_email_to_issued_documents';

    private const TABLES = ['invoices' => 'sales.invoice', 'credit_notes' => 'sales.credit-note', 'estimates' => 'sales.estimates'];

    private const COLUMNS = ['seller_phone', 'seller_email'];

    public function test_documents_issued_before_are_the_same_to_the_byte_and_are_never_made_again(): void
    {
        $this->replayLarkspurEstimates();
        $this->travelTo('2028-04-03 12:00:00');
        [$exit, $output] = $this->artisanRun('migrate:rollback', ['--step' => 1, '--force' => true]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame(self::FINGERPRINT_BEFORE, SchemaFingerprint::hash(SchemaFingerprint::describe(DB::connection())), 'the schema of the version before');
        $columns = $this->columns();
        $rows = $this->everyRow();
        $files = $this->filesKept();
        $served = $this->served();
        $this->assertGreaterThan(50, count($served), 'there is something to compare');

        [$exit, $output] = $this->artisanRun('migrate', ['--force' => true]);
        $this->assertSame(0, $exit, $output);
        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--check' => true]);
        $this->assertSame(0, $exit, $output);

        foreach ($this->columns() as $table => $has) {
            $this->assertSame([...$columns[$table], ...isset(self::TABLES[$table]) ? self::COLUMNS : []], $has, $table);
        }

        $this->assertTheDocumentsAreAsTheyWere($rows);
        $this->assertSame($files, $this->filesKept());

        // The owner fills in what is new. From here on, making a PDF would put it on one.
        $pdfs = new InvoicePdfs(app(Branding::class));
        $this->app->instance(InvoicePdfs::class, $pdfs);
        $this->post('/settings/branding/business', ['name' => 'Larkspur Piano Service', 'address' => '9 New Street', 'phone' => '(555) 555-0142', 'email' => 'office@example.com'])->assertSessionHasNoErrors();
        $this->assertSame('(555) 555-0142', app(SettingsStore::class)->business()['phone']);

        $this->assertSame($served, $this->served(), 'what the pages and the downloads serve');
        $this->assertSame(0, $pdfs->renders, 'no PDF was made');
        $this->assertTheDocumentsAreAsTheyWere($rows);
        $this->assertSame(array_diff_key($files, ['settings.json' => true]), array_diff_key($this->filesKept(), ['settings.json' => true]), 'the stored documents');

        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertSame(0, $pdfs->renders);
    }

    public function test_a_run_that_stopped_half_way_can_be_run_again(): void
    {
        $migration = require database_path('migrations/'.self::MIGRATION.'.php');
        $all = $this->columns();
        Schema::table('credit_notes', static fn ($table) => $table->dropColumn('seller_email'));
        Schema::table('estimates', static fn ($table) => $table->dropColumn(self::COLUMNS));

        $migration->up();
        $this->assertSame($all, $this->columns());
        $migration->up();
        $this->assertSame($all, $this->columns());

        $migration->down();
        $migration->down();

        foreach (array_keys(self::TABLES) as $table) {
            $this->assertSame([], array_intersect(self::COLUMNS, Schema::getColumnListing($table)));
        }

        $migration->up();
        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--check' => true]);
        $this->assertSame(0, $exit, $output);
    }

    /** @param array<string, list<array<string, mixed>>> $before */
    private function assertTheDocumentsAreAsTheyWere(array $before): void
    {
        $after = $this->everyRow();

        foreach (array_keys(self::TABLES) as $table) {
            $this->assertNotSame([], $before[$table], $table);
            $this->assertSame(array_map(static fn (array $row): array => $row + array_fill_keys(self::COLUMNS, null), $before[$table]), $after[$table], "{$table}: as they were, and the new columns empty");
        }
    }

    /** @return array<string, string> the address of each document's page and PDF => the SHA-256 of what it serves, less what is made anew for each visit */
    private function served(): array
    {
        $served = [];

        foreach (self::TABLES as $table => $route) {
            foreach (DB::table($table)->orderBy('id')->get(['id', 'pdf_sha256']) as $row) {
                $page = $this->get(route($route === 'sales.estimates' ? 'sales.estimates.show' : $route, $row->id))->assertOk();
                $served["{$table} {$row->id}"] = hash('sha256', (string) preg_replace('/(name="(?:_token|form_key|request_key|key)[^"]*" value=")[^"]*/', '$1', (string) $page->getContent()));

                if ($row->pdf_sha256 !== null) {
                    $served["{$table} {$row->id} pdf"] = $sent = hash('sha256', $this->sent($this->get(route("{$route}.pdf", $row->id))->assertOk()));
                    $this->assertSame($row->pdf_sha256, $sent, "{$table} {$row->id}: the PDF is the one that was stored when it was issued");
                }
            }
        }

        return $served;
    }

    private function sent(TestResponse $response): string
    {
        return $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
    }
}
