<?php

namespace Tests\Feature\Estimates;

use Anvil\Platform\Transfer\TableCatalog;
use App\Ledger\InsertOnlyTables;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateDraft;
use App\Models\EstimateDraftLine;
use App\Models\EstimateInvoicing;
use App\Models\EstimateLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PDOException;
use Tests\Concerns\RunsOnEngines;
use Tests\Feature\Invoicing\InvoicingTablesTest;
use Tests\Support\WritesEstimateRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The six tables of estimates (section P of the plan for 0.13) on whichever
 * engine ANVIL_TEST_DB selects: their columns and keys, what the keys refuse
 * (a number twice, one draft form, one answer's form or one line in a copy twice, an estimate
 * replaced twice, a delete of anything a row names), the models that read the rows back, and the
 * migrations going onto books that already hold rows.
 */
class EstimatesTablesTest extends TestCase
{
    use RunsOnEngines;
    use WritesEstimateRows;
    use WritesTheLarkspurLedger;

    /** The tables and their columns; "?" marks one that may be empty. */
    private const COLUMNS = [
        'estimates' => ['id', 'number', 'contact_id', 'estimate_date', 'good_until?', 'replaces_estimate_id?', 'to_name', 'to_address?', 'to_email?', 'seller_name', 'seller_address?', 'tax_rate_name?', 'tax_rate_millionths?', 'tax_exempt', 'tax_exempt_note?', 'subtotal_minor', 'taxable_minor', 'exempt_minor', 'tax_minor', 'total_minor', 'introduction?', 'notes?', 'terms?', 'pdf_sha256', 'issued_at', 'issued_by?', 'seller_phone?', 'seller_email?'],
        'estimate_lines' => ['id', 'estimate_id', 'line_no', 'item_id?', 'description', 'quantity', 'unit_price_minor', 'amount_minor', 'account_id', 'taxable'],
        'estimate_drafts' => ['id', 'contact_id?', 'estimate_date?', 'good_until?', 'introduction?', 'notes?', 'terms?', 'replaces_estimate_id?', 'version', 'issued_estimate_id?', 'form_key?', 'created_by?', 'created_at?', 'updated_at?'],
        'estimate_draft_lines' => ['id', 'draft_id', 'line_no', 'item_id?', 'description?', 'quantity?', 'unit_price_minor?', 'account_id?', 'taxable'],
        'estimate_answers' => ['id', 'estimate_id', 'answer', 'answer_date', 'note?', 'request_key', 'recorded_at', 'recorded_by?'],
        'estimate_invoicings' => ['id', 'estimate_line_id', 'invoice_draft_id', 'draft_line_no', 'request_key', 'recorded_at', 'recorded_by?'],
    ];

    private const MIGRATIONS = ['2026_12_28_100000_create_estimates_tables', '2026_12_28_100100_create_estimate_drafts_tables', '2026_12_28_100200_create_estimate_answers_table', '2026_12_29_100000_create_estimate_invoicings_table', '2026_12_31_100000_add_seller_phone_and_email_to_issued_documents'];

    /** @return array<string, int> */
    private function books(): array
    {
        $this->writeTheLarkspurLedger();

        return $this->writeEstimateRows();
    }

    public function test_the_tables_have_their_columns_and_only_the_issued_ones_are_insert_only(): void
    {
        $counts = $this->books();
        $this->assertSame(array_keys(self::COLUMNS), array_keys($counts));

        foreach (self::COLUMNS as $table => $columns) {
            $this->assertSame($columns, array_map(static fn (array $column): string => $column['name'].($column['nullable'] ? '?' : ''), Schema::getColumns($table)), $table);
            $this->assertSame($counts[$table], DB::table($table)->count(), $table);
            $this->assertSame(in_array($table, ['estimates', 'estimate_lines', 'estimate_answers', 'estimate_invoicings'], true), InsertOnlyTables::contains($table), $table);

            foreach ([$table, ...Schema::getColumnListing($table)] as $name) {
                $this->assertNotContains(strtolower($name), InvoicingTablesTest::RESERVED, "{$table}: {$name} is a reserved word on MySQL or MariaDB");
            }
        }
    }

    public function test_the_keys_refuse_a_number_a_form_an_answer_or_a_replacement_twice(): void
    {
        $this->books();
        $new = ['number' => 'EST-0009', 'replaces_estimate_id' => null];

        $this->assertRefused(fn () => DB::table('estimates')->insert($this->copyOf('estimates', [])), 'a number twice');
        $this->assertRefused(fn () => DB::table('estimates')->insert($this->copyOf('estimates', ['replaces_estimate_id' => Estimate::query()->min('id')] + $new)), 'an estimate replaced twice');
        $this->assertTrue(DB::table('estimates')->insert($this->copyOf('estimates', $new)));
        $this->assertRefused(fn () => DB::table('estimate_lines')->insert($this->copyOf('estimate_lines', [])), 'a line number twice');
        $this->assertRefused(fn () => DB::table('estimate_draft_lines')->insert($this->copyOf('estimate_draft_lines', [])), 'a line number twice');
        $this->assertRefused(fn () => DB::table('estimate_drafts')->insert($this->copyOf('estimate_drafts', ['issued_estimate_id' => null])), 'one form twice');
        $this->assertRefused(fn () => DB::table('estimate_drafts')->insert($this->copyOf('estimate_drafts', ['form_key' => null])), 'two drafts that became one estimate');
        $this->assertRefused(fn () => DB::table('estimate_answers')->insert($this->copyOf('estimate_answers', [])), 'one answer\'s form twice');
        $this->assertTrue(DB::table('estimate_answers')->insert($this->copyOf('estimate_answers', ['request_key' => md5('another form')])), 'an estimate answered again');
        $this->assertRefused(fn () => DB::table('estimate_invoicings')->insert($this->copyOf('estimate_invoicings', ['invoice_draft_id' => 7009])), 'one line twice in one copy');
        $this->assertTrue(DB::table('estimate_invoicings')->insert($this->copyOf('estimate_invoicings', ['request_key' => md5('another copy')])), 'a line taken again');
        // Two drafts may be written to replace one estimate: it is replaced when one of them is issued.
        $replacing = ['form_key' => null, 'issued_estimate_id' => null, 'replaces_estimate_id' => Estimate::query()->min('id')];
        $this->assertTrue(DB::table('estimate_drafts')->insert([$this->copyOf('estimate_drafts', $replacing), $this->copyOf('estimate_drafts', $replacing)]));
    }

    public function test_everything_a_row_names_must_exist_and_cannot_be_deleted(): void
    {
        $this->books();
        $names = [
            'estimates' => ['contact_id', 'replaces_estimate_id'], 'estimate_lines' => ['estimate_id', 'account_id'],
            'estimate_drafts' => ['contact_id', 'replaces_estimate_id', 'issued_estimate_id'], 'estimate_draft_lines' => ['draft_id', 'item_id', 'account_id'], 'estimate_answers' => ['estimate_id'],
            // Not its draft: a discarded one is deleted, and the row stays.
            'estimate_invoicings' => ['estimate_line_id'],
        ];
        $fresh = ['estimates' => ['number' => 'EST-0009'], 'estimate_lines' => ['line_no' => 9], 'estimate_drafts' => ['form_key' => null, 'issued_estimate_id' => null], 'estimate_draft_lines' => ['line_no' => 9], 'estimate_answers' => ['request_key' => md5('another form')], 'estimate_invoicings' => ['request_key' => md5('another copy')]];

        foreach ($names as $table => $columns) {
            $keys = Schema::getForeignKeys($table);
            $this->assertEqualsCanonicalizing($columns, array_merge(...array_column($keys, 'columns')), "{$table}: its foreign keys");

            foreach ($keys as $key) {
                $this->assertContains(strtolower($key['on_delete']), $key['columns'] === ['draft_id'] ? ['cascade'] : ['restrict', 'no action'], $table.' '.$key['columns'][0]);
            }

            foreach ($columns as $column) {
                $this->assertRefused(fn () => DB::table($table)->insert($this->copyOf($table, [$column => 999999] + $fresh[$table])), "{$table}.{$column} that does not exist");
            }
        }

        $contact = (int) DB::table('estimates')->value('contact_id');
        $this->assertRefused(fn () => DB::table('contacts')->where('id', $contact)->delete(), 'a contact an estimate names');
        $this->assertRefused(fn () => DB::table('items')->delete(), 'an item a draft names');
        $this->assertRefused(fn () => DB::table('estimates')->delete(), 'an estimate a draft, a line and an answer name');
        $this->assertRefused(fn () => DB::table('estimate_lines')->delete(), 'a line that was copied');
    }

    public function test_the_models_read_the_rows_and_an_issued_draft_is_read_only(): void
    {
        $this->books();
        [$first, $second, $exempt] = Estimate::query()->orderBy('id')->get()->all();
        $this->assertSame(['EST-0001', '2027-05-20', '2027-06-19', 49120, false], [$first->number, $first->estimate_date, $first->good_until, $first->total()->minor(), $first->tax_exempt]);
        $this->assertSame([$first->id, null, true], [$second->replaces?->id, $exempt->good_until, $exempt->tax_exempt]);
        $this->assertSame([['1.0000', 34000, false], ['1.0000', 14000, true]], $first->lines->map(static fn (EstimateLine $line): array => [$line->quantity, $line->amount()->minor(), $line->taxable])->all());
        $this->assertSame([$first->id, $first->contact_id], [$first->lines->first()?->estimate->id, $first->contact->id]);

        $this->assertSame([$second->id, null], [$first->replacedBy?->id, $second->replacedBy]);
        $this->assertSame([['declined', '2027-05-21', 'By phone: too dear.'], ['accepted', '2027-05-20', 'By phone, after all.']], $second->answers->map(static fn (EstimateAnswer $answer): array => [$answer->answer, $answer->answer_date, $answer->note])->all());
        $this->assertSame([$exempt->id, null], [$exempt->answers->sole()->estimate->id, $exempt->answers->sole()->note]);
        $this->assertSame([['Action regulation', 7001, 1], ['Hammers and dampers', 7001, 2], ['Hammers and dampers', 7002, 1]], EstimateInvoicing::query()->orderBy('id')->get()->map(static fn (EstimateInvoicing $row): array => [$row->line->description, $row->invoice_draft_id, $row->draft_line_no])->all());

        [$issued, $replacing, , $empty] = EstimateDraft::query()->orderBy('id')->get()->all();
        $this->assertSame([$first->id, $first->id, true, false, null], [$issued->issuedEstimate?->id, $replacing->replaces?->id, $issued->isIssued(), $empty->isIssued(), $empty->contact]);
        $this->assertNull($empty->lines->sole()->quantity);
        $this->assertSame($empty->id, $empty->lines->sole()->draft->id);

        foreach ([
            fn () => $issued->update(['notes' => 'Changed']), fn () => $issued->delete(), fn () => $issued->lines->first()?->update(['taxable' => false]), fn () => $issued->lines->first()?->delete(),
            fn () => EstimateDraftLine::query()->create(['draft_id' => $issued->id, 'line_no' => 9, 'taxable' => false]),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('An issued draft was changed.');
            } catch (LogicException $refused) {
                $this->assertStringContainsString('An issued draft is', $refused->getMessage());
            }
        }
    }

    public function test_the_tables_travel_in_foreign_key_order(): void
    {
        $order = array_flip(TableCatalog::read(DB::connection())->names());

        foreach (array_keys(self::COLUMNS) as $table) {
            foreach (Schema::getForeignKeys($table) as $key) {
                if ($key['foreign_table'] !== $table) {
                    $this->assertLessThan($order[$table], $order[$key['foreign_table']], "{$key['foreign_table']} goes before {$table}");
                }
            }
        }
    }

    public function test_the_migrations_go_onto_books_that_hold_rows_and_come_off_again(): void
    {
        $migrations = array_map(static fn (string $name): object => require database_path("migrations/{$name}.php"), self::MIGRATIONS);

        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        foreach (array_keys(self::COLUMNS) as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }

        $this->writeTheLarkspurLedger();
        $lines = DB::table('ledger_lines')->orderBy('id')->get()->all();

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertEquals($lines, DB::table('ledger_lines')->orderBy('id')->get()->all());
        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--check' => true]);
        $this->assertSame(0, $exit, $output);
        $this->writeEstimateRows();
    }

    /**
     * The table's first row without its id, with some columns changed.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function copyOf(string $table, array $changes): array
    {
        return array_merge(array_diff_key((array) DB::table($table)->orderBy('id')->first(), ['id' => true]), $changes);
    }

    private function assertRefused(callable $write, string $why): void
    {
        try {
            $write();
        } catch (PDOException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The database should have refused this row. '.$why);
    }
}
