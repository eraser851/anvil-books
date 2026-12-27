<?php

namespace Tests\Feature\Bills;

use App\Bills\BillsCheck;
use App\Bills\PayablesSettings;
use App\Ledger\LedgerFault;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\WritesBillRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The bills' part of anvil:documents:check (App\Bills\BillsCheck): silent on
 * books with no payables start date and no document, passing on sound rows,
 * and naming each thing changed behind the app's back. What was carried in and
 * what payables held before the start date may differ: that is a note, not a
 * fault. That the four earlier fixtures and the bills fixture pass is
 * BillsCheckFixturesTest's.
 */
class BillsCheckTest extends TestCase
{
    use RunsOnEngines;
    use WritesBillRows;
    use WritesTheLarkspurLedger;

    /** @return list<array{string, string}> */
    private function faults(): array
    {
        return array_map(static fn (LedgerFault $fault): array => [$fault->code, $fault->sentence], app(BillsCheck::class)->run());
    }

    public function test_books_without_bills_have_nothing_to_check_and_the_command_says_nothing_of_them(): void
    {
        $this->writeTheLarkspurLedger();
        $check = app(BillsCheck::class);

        $this->assertSame([[], false, 0, []], [$check->run(), $check->covers(), $check->count(), $check->notes()]);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame([0, 1], [$exit, substr_count($output, 'PASS:')]);
        $this->assertStringNotContainsString('bill', $output);
    }

    public function test_a_start_date_alone_is_checked_against_payables_and_what_is_not_carried_in_yet_is_a_note(): void
    {
        $this->writeTheLarkspurLedger();
        app(PayablesSettings::class)->setStartDate('2027-05-01');

        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('PASS: 0 bills, bill payments, vendor credits and refunds checked; every total matches its lines, nothing is applied twice over, and payables by vendor match them.', $output);
        // The fixture's own bills of December 2026, kept by journal entry, are still owed.
        $this->assertStringContainsString('NOTE (carried_in_differs): Cedar Lane Properties: from before the payables start date, May 1, 2027, payables hold $', $output);
        $this->assertStringContainsString(', but what was carried in comes to $0.00. It is not a fault.', $output);
    }

    public function test_sound_rows_pass_and_each_kind_of_document_is_counted(): void
    {
        $this->writeTheLarkspurLedger();
        $this->writeBillRows();

        $this->assertSame([], $this->faults());
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('PASS: 13 bills, bill payments, vendor credits and refunds checked;', $output);
    }

    /** @return array<string, array{Closure(): mixed, list<string>, string}> a change behind the app's back, the faults it makes, and what one says */
    public static function changes(): array
    {
        $set = static fn (string $table, int $id, array $values): Closure => static fn (): int => DB::table($table)->where('id', $id)->update($values);
        $apply = static fn (array $row): Closure => static fn (): bool => DB::table('bill_applications')->insert($row + [
            'vendor_bill_id' => 2, 'from_type' => 'payment', 'from_id' => 1, 'amount_minor' => 100, 'applied_date' => '2027-05-18', 'reason' => null, 'releases_application_id' => null,
            'request_key' => str_repeat('f', 32), 'line_no' => 1, 'recorded_at' => '2027-05-20 12:00:00', 'recorded_by' => 1,
        ]);
        $entryOf = static fn (string $table, int $id): int => (int) DB::table($table)->where('id', $id)->value('entry_id');

        return [
            'a line changed' => [$set('vendor_bill_lines', 1, ['amount_minor' => 32001]), ['totals_differ'], 'Bill 2: its total is $312.40, but its lines add up to $312.41.'],
            'a line lost' => [static fn (): int => DB::table('vendor_credit_lines')->where('vendor_credit_id', 1)->delete(), ['totals_differ'], 'Vendor credit 1: its total is $46.80, but its lines add up to $0.00.'],
            'a line on a carried-in bill' => [static fn (): bool => DB::table('vendor_bill_lines')->insert(['vendor_bill_id' => 1, 'line_no' => 1, 'account_id' => 1, 'amount_minor' => 5000]), ['totals_differ'], 'Bill 1: it is carried in, so it has no lines, but there are some.'],
            'an amount changed' => [$set('bill_payments', 3, ['amount_minor' => 12001]), ['entry_differs', 'payables_differ'], 'Bill payment 3: its entry J-97'],
            'a date changed' => [$set('vendor_bills', 2, ['bill_date' => '2027-05-03']), ['entry_differs'], 'Bill 2: it is dated May 3, 2027, but its entry J-9701 is dated May 4, 2027.'],
            'another vendor' => [static fn (): int => DB::table('bill_payments')->where('id', 3)->update(['contact_id' => DB::table('vendor_bills')->where('id', 2)->value('contact_id')]), ['entry_differs', 'application_differs', 'payables_differ', 'payables_differ'], 'Application 6: Bill payment 3 is of'],
            'another document\'s entry' => [static function () use ($entryOf): void {
                $other = $entryOf('vendor_bills', 4);
                DB::table('vendor_bills')->where('id', 4)->update(['entry_id' => null]);
                DB::table('bill_payments')->where('id', 3)->update(['entry_id' => $other]);
            }, ['entry_differs', 'entry_differs'], 'Bill 4: it has no entry of its own.'],
            'an entry on a carried-in bill' => [static fn (): int => DB::table('vendor_bills')->where('id', 1)->update(['entry_id' => DB::table('ledger_entries')->where('kind', 'journal')->value('id')]), ['entry_differs'], 'Bill 1: it is carried in, so nothing posts, but it names an entry.'],
            'more applied than a bill is' => [$apply(['from_id' => 1, 'vendor_bill_id' => 1]), ['applied_over_bill'], 'Bill 1: on May 18, 2027, $51.00 is applied to it, but it is of $50.00.'],
            'more used than a payment has' => [$apply(['amount_minor' => 2501]), ['applied_over_source'], 'Bill payment 1: on May 18, 2027, $300.01 of it is used, but it is of $300.00.'],
            'a void bill still paid' => [$apply(['vendor_bill_id' => 3, 'from_id' => 3]), ['applied_over_bill', 'applied_over_source'], 'Bill 3: on May 18, 2027, $1.00 is applied to it, but it is of $0.00, being void.'],
            'a void payment\'s release lost' => [static fn (): int => DB::table('bill_applications')->where('id', 5)->delete(), ['applied_over_bill', 'applied_over_source'], 'Bill payment 2: it is void, but $100.00 is still used.'],
            'an application of nothing' => [$apply(['from_id' => 99]), ['application_differs'], 'the payment or credit it names is not there.'],
            'an application below zero' => [$apply(['amount_minor' => -100]), ['application_differs'], 'not above $0.00.'],
            'a release of another amount' => [$apply(['releases_application_id' => 1, 'vendor_bill_id' => 1, 'amount_minor' => -4999]), ['application_differs'], 'it does not turn around application 1, which it releases.'],
            'a release of another bill\'s' => [$apply(['releases_application_id' => 1, 'amount_minor' => -5000]), ['application_differs'], 'it does not turn around application 1, which it releases.'],
            'an application from before its payment' => [$apply(['applied_date' => '2027-05-01']), ['application_differs'], 'it is dated May 1, 2027, but what it names is dated May '],
            'a release from before what it releases' => [$set('bill_applications', 5, ['applied_date' => '2027-05-08']), ['application_differs', 'applied_over_bill', 'applied_over_source'], 'Application 5: it is dated May 8, 2027, but what it names is dated May '],
            'a refund from before its credit' => [$set('vendor_credits', 2, ['credit_date' => '2027-05-20']), ['draws_differ'], 'Credit refund 1: it is dated May 14, 2027, but it draws from Vendor credit 2, dated May 20, 2027.'],
            'a draw changed' => [$set('vendor_credit_draws', 1, ['amount_minor' => 2999]), ['draws_differ'], 'Credit refund 1: it is of $55.00, but it draws $54.99 from credits.'],
            'a draw on nothing' => [$set('vendor_credit_draws', 1, ['from_id' => 99]), ['draws_differ'], 'Credit refund 1: a draw of $30.00 is not from a credit or a payment of its own vendor.'],
            'a credit used twice' => [$apply(['from_type' => 'credit', 'from_id' => 2]), ['applied_over_source'], 'Vendor credit 2: on May 18, 2027, $31.00 of it is used, but it is of $30.00.'],
            'credits above their bill' => [$set('vendor_credits', 2, ['vendor_bill_id' => 1, 'total_minor' => 5001]), ['credits_over_bill'], 'Bill 1: it is of $50.00, but the credits for it come to $50.01.'],
            'a credit for another vendor\'s bill' => [$set('vendor_credits', 4, ['vendor_bill_id' => 4]), ['credits_over_bill'], 'Vendor credit 4: it is for Bill 4, a bill of'],
            'a void lost' => [static fn (): int => DB::table('voids')->where('document_type', 'vendor_credit')->delete(), ['void_differs', 'payables_differ'], 'Vendor credit 3: its entry is turned around by J-97'],
            'a void\'s date changed' => [static fn (): int => DB::table('voids')->where('document_type', 'vendor_credit')->update(['void_date' => '2027-05-19']), ['void_differs'], 'Vendor credit 3: it is void from May 19, 2027, but its reversal J-97'],
            'a void that names another entry' => [static fn (): int => DB::table('voids')->where('document_type', 'vendor_credit')->update(['reversal_entry_id' => DB::table('ledger_entries')->min('id')]), ['void_differs'], 'Vendor credit 3: it is void, but the entry its void names does not turn its own around.'],
            'a ledger line changed' => [static fn (): int => DB::table('ledger_lines')->where('entry_id', $entryOf('vendor_bills', 2))->where('line_no', 1)->update(['amount_minor' => -31241]), ['entry_differs', 'payables_differ'], 'Bill 2: its entry J-9701 does not move payables by its $312.40 for '],
            'a posting to payables past the check' => [static function (): void {
                $entry = DB::table('ledger_entries')->insertGetId([
                    'number' => 'J-9790', 'entry_date' => '2027-05-18', 'kind' => 'journal', 'source_type' => 'journal_draft', 'source_id' => 9790, 'source_event' => 'posted',
                    'memo' => 'Past the check', 'reverses_entry_id' => null, 'posted_at' => '2027-05-20 12:00:00', 'posted_by' => 1, 'fingerprint' => str_repeat('e', 64),
                ]);
                DB::table('ledger_lines')->insert(['entry_id' => $entry, 'line_no' => 1, 'account_id' => DB::table('ledger_accounts')->where('role', 'payables')->value('id'), 'amount_minor' => -100, 'contact_id' => DB::table('vendor_bills')->value('contact_id'), 'memo' => null, 'entry_date' => '2027-05-18']);
            }, ['payables_differ'], 'payables moved by '],
        ];
    }

    /**
     * @param  Closure(): mixed  $change
     * @param  list<string>  $codes
     */
    #[DataProvider('changes')]
    public function test_a_change_behind_the_apps_back_is_named(Closure $change, array $codes, string $says): void
    {
        $this->writeTheLarkspurLedger();
        $this->writeBillRows();
        $change();
        $faults = $this->faults();

        $this->assertSame($codes, array_column($faults, 0), implode("\n", array_column($faults, 1)));
        $this->assertNotSame([], array_filter(array_column($faults, 1), static fn (string $sentence): bool => str_contains($sentence, $says)), implode("\n", array_column($faults, 1)));

        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString(sprintf('FAIL: %d %s in 13 bills, bill payments, vendor credits and refunds.', count($faults), count($faults) === 1 ? 'fault' : 'faults'), $output);
    }

    public function test_an_entry_from_before_reversed_after_the_start_date_is_no_fault(): void
    {
        $this->writeTheLarkspurLedger();
        $this->writeBillRows();
        $payables = (int) DB::table('ledger_accounts')->where('role', 'payables')->value('id');
        $was = DB::table('ledger_entries')->whereIn('id', DB::table('ledger_lines')->where('account_id', $payables)->select('entry_id'))->where('kind', 'journal')->orderByDesc('id')->first();
        $notes = $this->notes();
        $reversal = DB::table('ledger_entries')->insertGetId([
            'number' => 'J-9791', 'entry_date' => '2027-05-18', 'kind' => 'reversal', 'source_type' => 'ledger_entry', 'source_id' => $was->id, 'source_event' => 'reversed',
            'memo' => 'Entered by mistake', 'reverses_entry_id' => $was->id, 'posted_at' => '2027-05-20 12:00:00', 'posted_by' => 1, 'fingerprint' => str_repeat('e', 64),
        ]);

        foreach (DB::table('ledger_lines')->where('entry_id', $was->id)->get() as $line) {
            DB::table('ledger_lines')->insert(['id' => null, 'entry_id' => $reversal, 'amount_minor' => -$line->amount_minor, 'entry_date' => '2027-05-18'] + (array) $line);
        }

        // What it took off is owed no longer, so it is what was held before the start date that changes.
        $this->assertSame([], $this->faults());
        $this->assertNotSame($notes, $this->notes());
    }

    /** @return list<string> */
    private function notes(): array
    {
        $check = app(BillsCheck::class);
        $check->run();

        return $check->notes();
    }
}
