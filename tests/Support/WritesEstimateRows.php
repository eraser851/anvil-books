<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Rows of the estimates' six tables as section P of the plan for 0.13 shapes
 * them, written straight into the tables: an estimate that replaces another,
 * one to an exempt contact with no good-until date, their lines, the drafts
 * they were issued from, a draft with nothing on it yet, the answers: one
 * recorded over an earlier one, and one with no note, and the lines copied to
 * invoice drafts: two in one copy, and one of them in another. Their PDFs'
 * checksums name no stored file, so these are for the tables, not for what
 * reads them. Used with WritesTheLarkspurLedger.
 */
trait WritesEstimateRows
{
    /** @return array<string, int> each table of estimates => how many rows were written */
    protected function writeEstimateRows(): array
    {
        $at = '2027-05-20 12:00:00';
        $account = static fn (string $code): int => (int) DB::table('ledger_accounts')->where('code', $code)->value('id');
        $contact = (int) DB::table('contacts')->where('is_customer', true)->orderBy('id')->value('id');
        $item = DB::table('items')->insertGetId([
            'name' => 'Regulation', 'description' => 'Action regulation', 'unit_price_minor' => 34000, 'account_id' => $account('4010'),
            'taxable' => false, 'retired_at' => null, 'created_at' => $at, 'updated_at' => $at,
        ]);

        $estimate = static fn (int $number, array $row): int => (int) DB::table('estimates')->insertGetId($row + [
            'number' => sprintf('EST-%04d', $number), 'contact_id' => $contact, 'estimate_date' => '2027-05-20', 'good_until' => '2027-06-19', 'replaces_estimate_id' => null,
            'to_name' => 'Pinecrest Senior Living', 'to_address' => "1 Pinecrest Drive\nOxbrindle", 'to_email' => 'office@pinecrest-living.test', 'seller_name' => 'Larkspur Piano Service', 'seller_address' => null, 'seller_phone' => '(555) 555-0142', 'seller_email' => 'office@example.com',
            'tax_rate_name' => 'Sales tax', 'tax_rate_millionths' => 80000, 'tax_exempt' => false, 'tax_exempt_note' => null,
            'subtotal_minor' => 48000, 'taxable_minor' => 14000, 'exempt_minor' => 0, 'tax_minor' => 1120, 'total_minor' => 49120,
            'introduction' => 'Work on the piano in the day room.', 'notes' => null, 'terms' => null, 'pdf_sha256' => hash('sha256', "estimate {$number}"), 'issued_at' => $at, 'issued_by' => 1,
        ]);
        $line = static fn (string $table, string $of, int $id, int $no, array $row): bool => DB::table($table)->insert($row + [
            $of => $id, 'line_no' => $no, 'item_id' => null, 'description' => 'Hammers and dampers', 'quantity' => '1.0000', 'unit_price_minor' => 14000, 'account_id' => $account('4010'), 'taxable' => true,
        ]);
        $draft = static fn (array $row): int => (int) DB::table('estimate_drafts')->insertGetId($row + [
            'contact_id' => $contact, 'estimate_date' => '2027-05-20', 'good_until' => null, 'introduction' => null, 'notes' => null, 'terms' => null, 'replaces_estimate_id' => null,
            'version' => 2, 'issued_estimate_id' => null, 'form_key' => null, 'created_by' => 1, 'created_at' => $at, 'updated_at' => $at,
        ]);

        $first = $estimate(1, []);
        $second = $estimate(2, ['replaces_estimate_id' => $first]);
        $exempt = $estimate(3, ['seller_phone' => null, 'seller_email' => null, 'good_until' => null, 'tax_exempt' => true, 'tax_exempt_note' => 'A school.', 'subtotal_minor' => 14000, 'taxable_minor' => 0, 'exempt_minor' => 14000, 'tax_minor' => 0, 'total_minor' => 14000]);

        foreach ([$first, $second] as $id) {
            $line('estimate_lines', 'estimate_id', $id, 1, ['item_id' => $item, 'description' => 'Action regulation', 'unit_price_minor' => 34000, 'amount_minor' => 34000, 'taxable' => false]);
            $line('estimate_lines', 'estimate_id', $id, 2, ['amount_minor' => 14000]);
        }

        $line('estimate_lines', 'estimate_id', $exempt, 1, ['amount_minor' => 14000]);
        $line('estimate_draft_lines', 'draft_id', $draft(['issued_estimate_id' => $first, 'form_key' => '0f0e0d0c-0b0a-4908-8706-050403020100']), 1, ['item_id' => $item]);
        $line('estimate_draft_lines', 'draft_id', $draft(['issued_estimate_id' => $second, 'replaces_estimate_id' => $first]), 1, []);
        $line('estimate_draft_lines', 'draft_id', $draft(['issued_estimate_id' => $exempt]), 1, []);
        $line('estimate_draft_lines', 'draft_id', $draft(['contact_id' => null, 'estimate_date' => null, 'version' => 1]), 1, ['description' => null, 'quantity' => null, 'unit_price_minor' => null, 'account_id' => null, 'taxable' => false]);

        $answer = static fn (int $of, string $said, string $date, ?string $note): bool => DB::table('estimate_answers')->insert([
            'estimate_id' => $of, 'answer' => $said, 'answer_date' => $date, 'note' => $note, 'request_key' => md5("answer {$of} {$said}"), 'recorded_at' => $at, 'recorded_by' => 1,
        ]);
        $answer($second, 'declined', '2027-05-21', 'By phone: too dear.');
        $answer($second, 'accepted', '2027-05-20', 'By phone, after all.');
        $answer($exempt, 'accepted', '2027-05-22', null);

        // The drafts are numbers alone, as they are once a draft is discarded.
        $lines = DB::table('estimate_lines')->where('estimate_id', $second)->orderBy('line_no')->pluck('id')->all();
        $copied = static fn (string $form, int $draft, int $place, int $line): bool => DB::table('estimate_invoicings')->insert([
            'estimate_line_id' => $line, 'invoice_draft_id' => $draft, 'draft_line_no' => $place, 'request_key' => md5($form), 'recorded_at' => $at, 'recorded_by' => 1,
        ]);
        $copied('both', 7001, 1, $lines[0]);
        $copied('both', 7001, 2, $lines[1]);
        $copied('the second again', 7002, 1, $lines[1]);

        return ['estimates' => 3, 'estimate_lines' => 5, 'estimate_drafts' => 4, 'estimate_draft_lines' => 4, 'estimate_answers' => 3, 'estimate_invoicings' => 3];
    }
}
