<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The bills fixture, written before any code for vendor bills: what Larkspur
 * Piano Service owes its vendors, October and November 2027 (a SYNTHETIC
 * business; every name, number and figure is invented), continuing the
 * fixtures in LarkspurYear, LarkspurInvoicing, LarkspurExpenses and
 * LarkspurBank, which it reads and never changes. Its expected figures
 * (LarkspurBills/expected.json) are what LarkspurBills/expectations.php works
 * out from bills.json and the four earlier inputs, so a change to the data
 * cannot leave them stale. The figures worked out by hand
 * (LarkspurBills/WORKED.md) guard the script itself: each is written out here
 * as a number, not read from the script. The shape of bills.json is checked
 * here a second time with code of its own. No Books class is used; vendor
 * bills do not exist yet.
 */
class LarkspurBillsExpectationsTest extends TestCase
{
    private static function read(string $file): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/'.$file)), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function input(): array
    {
        return self::read('LarkspurBills/bills.json');
    }

    private static function expected(): array
    {
        return self::read('LarkspurBills/expected.json');
    }

    public function test_expected_json_is_what_the_script_works_out(): void
    {
        $computed = require base_path('tests/Support/LarkspurBills/expectations.php');
        $json = json_encode($computed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame((string) file_get_contents(base_path('tests/Support/LarkspurBills/expected.json')), $json);
    }

    public function test_the_scripts_own_checks_pass(): void
    {
        // The four earlier stories posted again equal their expected.json up to September 30, 2027; every entry and the
        // ledger sum to zero; after every event, and on every day, payables by vendor are what the bills are owed less
        // the credits held; each refused attempt breaks exactly the rule it names and changes nothing.
        $checks = self::expected()['checks'];

        $this->assertSame(1302, $checks['total']);
        $this->assertSame([], $checks['failed']);
    }

    public function test_the_input_is_well_formed(): void
    {
        $b = self::input();
        $bank = self::read('LarkspurBank/expected.json');

        $this->assertStringStartsWith('SYNTHETIC.', $b['about']);
        $this->assertSame([$bank['counts']['entries'], $bank['counts']['last_new_entry']], [$b['continues']['entries_before'], $b['continues']['last_entry_number']]);
        foreach ($b['continues']['rows_before'] as $table => $rows) {
            $this->assertSame($bank['last_ids'][$table], $rows, $table);
        }
        $this->assertSame('2027-10-01', $b['setup']['date']);

        // Events: keys unique, in the order they are done; amounts whole cents above zero, a document's parts adding up to it.
        $types = ['journal', 'payables_start', 'carried_in_bill', 'bill', 'payment', 'payment_run', 'vendor_credit', 'bill_payment', 'expense', 'void', 'use_credit', 'vendor_credit_refund', 'typed_lines'];
        $done = ['setup' => $b['setup']['date']];
        $bills = [];
        $previous = $b['setup']['date'];
        foreach ($b['events'] as $e) {
            $this->assertArrayNotHasKey($e['key'], $done);
            $this->assertContains($e['type'], $types);
            $this->assertGreaterThanOrEqual($previous, $e['done_on'], $e['key']);
            $this->assertLessThanOrEqual($e['done_on'], $e['date'] ?? $e['done_on'], $e['key']);
            $this->assertNotSame('', $e['what']);
            if (in_array($e['type'], ['bill', 'vendor_credit', 'expense'], true)) {
                $this->assertGreaterThan(0, $e['amount'], $e['key']);
                $this->assertSame($e['amount'], array_sum(array_column($e['lines'], 'amount')), $e['key']);
            }
            foreach ($e['type'] === 'payment_run' ? $e['payments'] : ($e['type'] === 'bill_payment' ? [$e] : []) as $p) {
                $applied = array_sum(array_column($p['applications'], 'amount'));
                $this->assertSame($p['keep_credit'] ?? false, $applied < $p['amount'], $p['key']);
                $this->assertLessThanOrEqual($p['amount'], $applied, $p['key']);
                foreach ($p['applications'] as $a) {
                    $this->assertSame($p['vendor'], $bills[$a['bill']], $p['key']);
                }
                $done[$p['key']] = $e['done_on'];
            }
            if (in_array($e['type'], ['bill', 'carried_in_bill'], true)) {
                $bills[$e['key']] = $e['vendor'];
                $this->assertGreaterThanOrEqual($e['date'], $e['due_date'], $e['key']);
            }
            foreach ([$e['document'] ?? null, $e['type'] === 'vendor_credit' ? $e['bill'] : null, $e['copied_from'] ?? null] as $named) {
                $this->assertTrue($named === null || isset($done[$named]), $e['key']);
            }
            $previous = $done[$e['key']] = $e['done_on'];
        }
        $this->assertCount(27, $b['events']);
        $this->assertCount(9, $bills);
        foreach ($b['lock_changes'] as $c) {
            $this->assertGreaterThanOrEqual($done[$c['after_event']], $c['changed_on']);
            $done[$c['key']] = $c['changed_on'];
        }

        // The attempts: each names what it follows and, when refused, one reason that is explained; every reason is used.
        $used = [];
        foreach ($b['not_posted'] as $np) {
            $this->assertArrayHasKey($np['after'], $done, $np['key']);
            $this->assertGreaterThanOrEqual($done[$np['after']], $np['attempted_on'], $np['key']);
            $this->assertCount($np['outcome'] === 'refused' ? 1 : 0, $np['refused_because'], $np['key']);
            $this->assertArrayHasKey($np['action'] === 'repeat' ? 'of' : $np['action'], $np);
            array_push($used, ...$np['refused_because']);
        }
        $this->assertEqualsCanonicalizing(array_keys($b['conventions']['refusal_reasons']), array_values(array_unique($used)));

        // How the fixture reads what the plan left open is stated once in the conventions; WORKED.md and CONVENTIONS.md name each.
        $worked = (string) file_get_contents(base_path('tests/Support/LarkspurBills/WORKED.md'));
        $conventions = (string) file_get_contents(base_path('tests/Support/LarkspurBills/CONVENTIONS.md'));
        foreach (array_keys($b['conventions']) as $k) {
            if ($k !== 'about') {
                $this->assertStringContainsString('(`'.$k.'`)', $worked, $k);
                $this->assertStringContainsString('`'.$k.'`', $conventions, $k);
            }
        }
        $this->assertStringContainsString('**SYNTHETIC.**', $worked);
        $this->assertStringContainsString('## Choices the plan left open', $worked);

        // No path from any machine in the fixture's files.
        foreach (['bills.json', 'expectations.php', 'WORKED.md', 'CONVENTIONS.md', 'expected.json'] as $f) {
            $this->assertDoesNotMatchRegularExpression('/\b[A-Za-z]:[\\\\\/]|\/Users\/|\/home\//', (string) file_get_contents(base_path('tests/Support/LarkspurBills/'.$f)), $f);
        }
    }

    public function test_the_entries_by_hand(): void
    {
        $e = self::expected();
        $by = array_column($e['entries'], null, 'number');

        $this->assertSame([197, 24, 221, 'J-0197', 'J-0220'], [$e['counts']['entries_before'], $e['counts']['entries_posted'], $e['counts']['entries'], $e['counts']['first_new_entry'], $e['counts']['last_new_entry']]);
        $this->assertSame(['bill_payment' => 8, 'customer_payment' => 1, 'expense' => 1, 'journal' => 1, 'reversal' => 2, 'vendor_bill' => 8, 'vendor_credit' => 2, 'vendor_credit_refund' => 1], $e['counts']['by_kind']);

        // Every entry: its date and its lines in order, a debit above zero.
        $this->assertSame([
            'J-0197' => ['2027-10-01', ['6100', 15000], ['2100', -15000]],
            'J-0198' => ['2027-10-04', ['2100', -85000], ['6010', 85000]],
            'J-0199' => ['2027-10-06', ['2100', -31240], ['5010', 18740], ['1500', 12500]],
            'J-0200' => ['2027-10-08', ['1010', 91480], ['1200', -91480]],
            'J-0201' => ['2027-10-08', ['1010', -15000], ['2100', 15000]],
            'J-0202' => ['2027-10-08', ['1010', -85000], ['2100', 85000]],
            'J-0203' => ['2027-10-14', ['2100', 4680], ['5010', -4680]],
            'J-0204' => ['2027-10-18', ['2100', -9625], ['5010', 9625]],
            'J-0205' => ['2027-10-20', ['2100', -26800], ['6030', 26800]],
            'J-0206' => ['2027-10-25', ['1010', -10000], ['2100', 10000]],
            'J-0207' => ['2027-10-29', ['2010', -12000], ['6120', 12000]],
            'J-0208' => ['2027-10-29', ['2100', -12000], ['6120', 12000]],
            'J-0209' => ['2027-11-03', ['1010', -40000], ['2100', 40000]],
            'J-0210' => ['2027-11-05', ['2100', 12000], ['6120', -12000]],
            'J-0211' => ['2027-11-08', ['2100', -8815], ['5010', 8815]],
            'J-0212' => ['2027-11-10', ['2100', -85000], ['6010', 85000]],
            'J-0213' => ['2027-11-10', ['1010', -85000], ['2100', 85000]],
            'J-0214' => ['2027-11-12', ['1020', -16800], ['2100', 16800]],
            'J-0215' => ['2027-11-12', ['1020', 16800], ['2100', -16800]],
            'J-0216' => ['2027-11-12', ['1010', -16800], ['2100', 16800]],
            'J-0217' => ['2027-11-15', ['2100', 3000], ['5010', -3000]],
            'J-0218' => ['2027-11-18', ['1010', 3000], ['2100', -3000]],
            'J-0219' => ['2027-11-22', ['1010', -5000], ['2100', 5000]],
            'J-0220' => ['2027-11-22', ['2100', -64200], ['1300', 64200]],
        ], array_map(static fn (array $q): array => [$q['date'], ...array_map(static fn (array $l): array => [$l['account'], $l['debit'] - $l['credit']], $q['lines'])], $by));

        // Section H's sources, and the vendor on every line of the new kinds.
        $this->assertSame([
            ['type' => 'vendor_bill', 'id' => 3, 'event' => 'recorded'], ['type' => 'vendor_credit', 'id' => 1, 'event' => 'recorded'],
            ['type' => 'bill_payment', 'id' => 4, 'event' => 'paid'], ['type' => 'vendor_credit_refund', 'id' => 1, 'event' => 'refunded'],
        ], [$by['J-0199']['source'], $by['J-0203']['source'], $by['J-0209']['source'], $by['J-0218']['source']]);
        foreach ($by as $n => $q) {
            if (in_array($q['kind'], ['vendor_bill', 'vendor_credit', 'bill_payment', 'vendor_credit_refund'], true)) {
                $this->assertCount(1, array_unique(array_column($q['lines'], 'contact')), $n);
                $this->assertNotNull($q['lines'][0]['contact'], $n);
            }
        }
        $this->assertSame(['J-0208', 'J-0214'], [$by['J-0210']['reverses'], $by['J-0215']['reverses']]);
    }

    public function test_the_documents_by_hand(): void
    {
        $e = self::expected();
        $bills = array_column($e['vendor_bills'], null, 'label');
        $payments = array_column($e['bill_payments'], null, 'label');

        $this->assertSame([
            'Bill 1' => ['carried_in', '2027-10-01', '2027-10-01', 15000, null],
            'Bill 2' => ['bill', '2027-10-04', '2027-10-10', 85000, 'J-0198'],
            'Bill 3' => ['bill', '2027-10-06', '2027-11-05', 31240, 'J-0199'],
            'Bill 4' => ['bill', '2027-10-18', '2027-11-17', 9625, 'J-0204'],
            'Bill 5' => ['bill', '2027-10-20', '2027-11-03', 26800, 'J-0205'],
            'Bill 6' => ['bill', '2027-10-29', '2027-10-29', 12000, 'J-0208'],
            'Bill 7' => ['bill', '2027-11-08', '2027-12-08', 8815, 'J-0211'],
            'Bill 8' => ['bill', '2027-11-10', '2027-11-10', 85000, 'J-0212'],
            'Bill 9' => ['bill', '2027-11-22', '2027-12-22', 64200, 'J-0220'],
        ], array_map(static fn (array $q): array => [$q['kind'], $q['bill_date'], $q['due_date'], $q['total'], $q['entry']], $bills));
        $this->assertSame([], $bills['Bill 1']['lines']);
        $this->assertSame([
            'Bill payment 1' => ['Ashgrove Accounting', '1010', 'check', '1208', 15000],
            'Bill payment 2' => ['Cedar Lane Properties', '1010', 'check', '1209', 85000],
            'Bill payment 3' => ['Corliss Fuel and Auto', '1010', 'bank_transfer', null, 10000],
            'Bill payment 4' => ['Keyline Parts Supply', '1010', 'check', '1210', 40000],
            'Bill payment 5' => ['Cedar Lane Properties', '1010', 'check', '1211', 85000],
            'Bill payment 6' => ['Corliss Fuel and Auto', '1020', 'bank_transfer', null, 16800],
            'Bill payment 7' => ['Corliss Fuel and Auto', '1010', 'bank_transfer', null, 16800],
            'Bill payment 8' => ['Keyline Parts Supply', '1010', 'other', null, 5000],
        ], array_map(static fn (array $q): array => [$q['vendor'], $q['account'], $q['method'], $q['reference'], $q['amount']], $payments));
        // The run pays by the vendor's name, and the two payments' entries follow.
        $this->assertSame([['J-0201', 'run-oct|ashgrove'], ['J-0202', 'run-oct|cedar']], array_map(static fn (string $p): array => [$payments[$p]['entry'], $payments[$p]['request_key']], ['Bill payment 1', 'Bill payment 2']));
        // The copy names the payment it copies, as a bill's row would; no other row names one.
        $this->assertSame(array_fill_keys(array_keys($bills), null), array_map(static fn (array $q): ?string => $q['copied_from'], $bills));
        $this->assertSame(['Bill payment 7' => 'Bill payment 6'] + array_fill_keys(array_keys($payments), null), ['Bill payment 7' => $payments['Bill payment 7']['copied_from']] + array_map(static fn (array $q): ?string => $q['copied_from'], $payments));
        $this->assertSame([[4680, 'Bill 3', 'J-0203'], [3000, null, 'J-0217']], array_map(static fn (array $q): array => [$q['total'], $q['bill'], $q['entry']], $e['vendor_credits']));

        // What was applied to what, the release of row 9 among it.
        $this->assertSame([
            ['Bill 1', 'Bill payment 1', 15000, '2027-10-08', null], ['Bill 2', 'Bill payment 2', 85000, '2027-10-08', null], ['Bill 3', 'Vendor credit 1', 4680, '2027-10-14', null],
            ['Bill 5', 'Bill payment 3', 10000, '2027-10-25', null], ['Bill 3', 'Bill payment 4', 26560, '2027-11-03', null], ['Bill 4', 'Bill payment 4', 9625, '2027-11-03', null],
            ['Bill 7', 'Bill payment 4', 3815, '2027-11-08', null], ['Bill 8', 'Bill payment 5', 85000, '2027-11-10', null], ['Bill 5', 'Bill payment 6', 16800, '2027-11-12', null],
            ['Bill 5', 'Bill payment 6', -16800, '2027-11-12', 9], ['Bill 5', 'Bill payment 7', 16800, '2027-11-12', null], ['Bill 7', 'Bill payment 8', 5000, '2027-11-22', null],
        ], array_map(static fn (array $a): array => [$a['bill'], $a['from_document'], $a['amount'], $a['date'], $a['releases']], $e['bill_applications']));
        $this->assertSame(range(1, 12), array_column($e['bill_applications'], 'id'));
        $this->assertSame([31240 - 4680, 40000 - 26560 - 9625, 8815 - 3815], [26560, $payments['Bill payment 4']['kept_as_credit'], $bills['Bill 7']['owed_from']['2027-11-08']]);
        $this->assertSame([['id' => 1, 'refund' => 'Credit refund 1', 'from' => 'credit', 'from_document' => 'Vendor credit 2', 'amount' => 3000]], $e['vendor_credit_draws']);
        $this->assertSame([[8, 'vendor_bill', 'Bill 6', '2027-11-05'], [9, 'bill_payment', 'Bill payment 6', '2027-11-12']], array_map(static fn (array $q): array => [$q['id'], $q['document_type'], $q['document'], $q['date']], $e['voids']));

        // The start date and what was carried in: by vendor, the day before.
        $this->assertSame(['id' => 1, 'start_date' => '2027-10-02'], $e['payables_settings']);
        $this->assertSame(['2027-10-01', 15000, 15000, true], [$e['carried_in_check']['on'], $e['carried_in_check']['total_carried_in'], $e['carried_in_check']['total_payables'], $e['carried_in_check']['agrees']]);
        $this->assertSame(['carried_in_bills' => 15000, 'carried_in_credits' => 0, 'payables' => 15000, 'difference' => 0], $e['carried_in_check']['by_vendor']['Ashgrove Accounting']);

        // The run beside checking's balance; the bank's line and its key; the notices; Hollis.
        $this->assertSame([100000, 326171 + 91480, 317651], [$e['payment_runs']['run-oct']['total'], $e['payment_runs']['run-oct']['account_balance_before'], $e['payment_runs']['run-oct']['account_balance_after']]);
        $this->assertSame([22, -5000, 21, substr(hash('sha256', 'bank-line|22|bill_payment|0'), 0, 32)], [$e['bank']['bank_lines'][0]['id'], $e['bank']['bank_lines'][0]['amount'], $e['bank']['matches'][0]['id'], $e['bank']['matches'][0]['request_key']]);
        $this->assertSame($e['bank']['matches'][0]['request_key'], $payments['Bill payment 8']['request_key']);
        $this->assertSame([[0, 0], [1, 5000]], array_values(array_map(static fn (array $q): array => [$q['open_bills'], $q['owed']], $e['open_bill_notices'])));
        $this->assertSame(['invoices_open' => ['INV-1056' => 15000], 'credit' => 15000, 'receivables' => 0], $e['hollis_after_it_pays']);
    }

    public function test_the_check_numbers_suggested_by_hand(): void
    {
        // Every check from checking in the inputs, read here again: money out by the method check, of any kind (the year's entries have no method).
        $checks = [];
        foreach (['LarkspurInvoicing/invoicing.json', 'LarkspurExpenses/expenses.json', 'LarkspurBank/bank.json', 'LarkspurBills/bills.json'] as $file) {
            foreach (self::read($file)['events'] as $e) {
                $from = in_array($e['type'], ['refund', 'bill_payment', 'payment_run'], true) ? $e['account'] : ($e['paid_from'] ?? null);
                foreach ($from === '1010' && $e['method'] === 'check' ? $e['payments'] ?? [$e] : [] as $p) {
                    $checks[$p['reference']] = $e['date'];
                }
            }
        }
        $this->assertSame([
            1302 => '2027-03-24', 1201 => '2027-05-03', 1202 => '2027-05-05', 1203 => '2027-05-20', 1204 => '2027-06-01', 1205 => '2027-07-01', 1206 => '2027-08-03', 1207 => '2027-08-28',
            1208 => '2027-10-08', 1209 => '2027-10-08', 1210 => '2027-11-03', 1211 => '2027-11-10',
        ], $checks);

        // One more than the check dated latest, the largest number of that date: 1207, then 1209 of the run's two, then 1210.
        $this->assertSame([
            'pay-ashgrove-oct' => ['account' => '1010', 'suggested' => '1208', 'used' => '1208'],
            'pay-cedar-oct' => ['account' => '1010', 'suggested' => '1209', 'used' => '1209'],
            'pay-keyline-nov' => ['account' => '1010', 'suggested' => '1210', 'used' => '1210'],
            'pay-cedar-nov' => ['account' => '1010', 'suggested' => '1211', 'used' => '1211'],
        ], self::expected()['check_numbers']);
    }

    public function test_what_is_owed_by_hand(): void
    {
        $e = self::expected();

        // Payables at the end of every day something changes.
        $this->assertSame([
            '2027-10-01' => 15000, '2027-10-04' => 100000, '2027-10-06' => 131240, '2027-10-08' => 31240, '2027-10-14' => 26560, '2027-10-18' => 36185, '2027-10-20' => 62985, '2027-10-25' => 52985, '2027-10-29' => 64985,
            '2027-11-03' => 24985, '2027-11-05' => 12985, '2027-11-08' => 21800, '2027-11-10' => 21800, '2027-11-12' => 5000, '2027-11-15' => 2000, '2027-11-18' => 5000, '2027-11-22' => 64200,
        ], array_map(static fn (array $d): int => $d['payables'], $e['owed_by_day']));
        $this->assertSame(['Bill 6' => 12000, 'Bill 5' => 16800], $e['owed_by_day']['2027-11-03']['bills']);
        // The two times Keyline holds a credit.
        $credits = array_filter(array_map(static fn (array $d): int => array_sum(array_column($d['vendors'], 'credit')), $e['owed_by_day']));
        $this->assertSame(['2027-11-03' => 3815, '2027-11-05' => 3815, '2027-11-15' => 3000], $credits);

        // What you owe, by age: not due, 1 to 30, 31 to 60, 61 to 90, over 90, credits, total; and payables beside it.
        $ages = array_map(static fn (array $q): array => [...array_values($q['total']), $q['payables_on_the_trial_balance']], $e['what_you_owe']);
        $this->assertSame([
            '2027-10-31' => [52985, 12000, 0, 0, 0, 0, 64985, 64985],
            '2027-11-10' => [5000, 16800, 0, 0, 0, 0, 21800, 21800],
            '2027-11-30' => [64200, 0, 0, 0, 0, 0, 64200, 64200],
        ], $ages);
        $totals = static fn (string $d): array => array_map(static fn (array $r): int => $r['total'], $e['what_you_owe'][$d]['by_vendor']);
        $this->assertSame(['Corliss Fuel and Auto' => 16800, 'Keyline Parts Supply' => 36185, 'Pellbrook Hosting' => 12000], $totals('2027-10-31'));
        $this->assertSame(['Corliss Fuel and Auto' => 16800, 'Keyline Parts Supply' => 5000], $totals('2027-11-10'));
        $this->assertSame(['Brightwater Mutual' => 64200], $totals('2027-11-30'));
        $this->assertSame(['Bill 5' => 7, 'Bill 7' => 0], array_column($e['what_you_owe']['2027-11-10']['open_bills'], 'days_late', 'bill'));
        $this->assertSame([[2, 43360, 1, 12000], [0, 0, 1, 16800], [0, 0, 0, 0]], array_values(array_map(static fn (array $h): array => [...array_values($h['due_in_seven_days']), ...array_values($h['late'])], $e['home'])));
    }

    public function test_the_balances_and_reports_by_hand(): void
    {
        $e = self::expected();
        $day = $e['balances_by_day']['days'];

        // Checking, savings, the card as owed, receivables, payables.
        $this->assertSame([326171, 458628, 16420, 107980, 0], $day['2027-09-30']);
        $this->assertSame([326171 + 91480 - 85000 - 15000 - 10000, 458628, 16420 + 12000, 107980 - 91480, 64985], $day['2027-10-31']);
        $this->assertSame([307651 - 40000 - 85000 - 16800 + 3000 - 5000, 458628, 28420, 16500, 64200], $day['2027-11-30']);
        $this->assertSame([307651, 163851], [$day['2027-10-31'][0], $day['2027-11-30'][0]]);

        $is = $e['income_statements'];
        $costs = static fn (string $m): array => array_column([...$is[$m]['cost_of_sales'], ...$is[$m]['expenses']], 'amount', 'code');
        $this->assertSame(['5010' => 23685, '6010' => 85000, '6030' => 26800, '6100' => 15000, '6120' => 24000], $costs('2027-10'));
        $this->assertSame(['5010' => 5815, '6010' => 85000, '6120' => -12000], $costs('2027-11'));
        $this->assertSame([-174485, -78815, -253300], [$is['2027-10']['net_income'], $is['2027-11']['net_income'], $is['2027-10-to-11']['net_income']]);

        $sheet = static fn (string $d): array => [$e['balance_sheets'][$d]['total_assets'], $e['balance_sheets'][$d]['total_liabilities'], $e['balance_sheets'][$d]['total_equity']];
        $this->assertSame([1799179, 424743, 1374436], $sheet('2027-10-31'));
        $this->assertSame([1719579, 423958, 1295621], $sheet('2027-11-30'));
        $this->assertSame([[5944540, 5944540], [5943755, 5943755]], array_map(static fn (string $d): array => [$e['trial_balances'][$d]['debit_total'], $e['trial_balances'][$d]['credit_total']], ['2027-10-31', '2027-11-30']));

        // What vendors were paid by bill, and money out.
        $paid = $e['bill_payments_by_vendor']['2027-10-to-11'];
        $this->assertSame([256800, 3000, 253800], [$paid['paid'], $paid['refunded'], $paid['net']]);
        $this->assertSame(['Ashgrove Accounting' => 15000, 'Cedar Lane Properties' => 170000, 'Corliss Fuel and Auto' => 26800, 'Keyline Parts Supply' => 45000], array_map(static fn (array $r): int => $r['paid'], $paid['by_vendor']));
        $this->assertSame([110000 + 12000, 146800 - 3000], [$e['money_out']['2027-10']['total'], $e['money_out']['2027-11']['total']]);

        // The plan's own table, every figure typed from it.
        $this->assertCount(31, $e['plan_figures']);
        $this->assertSame([], array_filter($e['plan_figures'], static fn (array $q): bool => ! $q['agrees']));
    }

    public function test_the_attempts_that_must_be_refused_or_answered_with_the_first_result(): void
    {
        $e = self::expected();
        $np = array_column($e['not_posted'], null, 'key');

        $this->assertSame([25, ['refused' => 17, 'returns_existing' => 8]], [$e['counts']['not_posted'], $e['counts']['not_posted_by_outcome']]);
        $this->assertSame([
            'journal-on-payables' => 'payables_only_through_bills',
            'expense-on-payables' => 'payables_only_through_bills',
            'vendor-refund-on-payables' => 'payables_only_through_bills',
            'second-start-date' => 'start_date_fixed',
            'same-number-again' => 'duplicate_bill_number',
            'bill-line-on-payables' => 'account_not_allowed_on_bill',
            'bill-line-on-checking' => 'account_not_allowed_on_bill',
            'bill-a-cent-short' => 'lines_not_equal_amount',
            'credit-above-its-bill' => 'credit_over_bill',
            'payment-of-anothers-bill' => 'bill_other_vendor',
            'payment-over-without-tick' => 'leftover_not_kept_as_credit',
            'void-bill-while-paid' => 'bill_has_applications',
            'bill-in-closed-books' => 'date_in_closed_books',
            'void-before-its-bill' => 'void_before_document_date',
            'credit-used-twice' => 'application_over_credit',
            'void-payment-the-bank-has' => 'entry_matched',
            'retire-brightwater' => 'vendor_has_balance',
        ], array_map(static fn (array $q): string => implode(',', $q['refused_because']), array_filter($np, static fn (array $q): bool => $q['outcome'] === 'refused')));
        $this->assertSame([['Bill 3'], ['Vendor credit 1', 'Bill payment 4']], [$np['same-number-again']['names'], $np['void-bill-while-paid']['names']]);
        foreach ($np as $q) {
            $this->assertSame($q['refused_because'], $q['applying_it_would_break'], $q['key']);
            $this->assertTrue($q['wrote_nothing'], $q['key']);
        }
        // Each form sent twice returns what the first made.
        $this->assertSame([
            'bill-form-twice' => 'Bill 3 (J-0199)', 'run-form-twice' => 'Bill payment 1 (J-0201) and Bill payment 2 (J-0202)', 'credit-form-twice' => 'Vendor credit 1 (J-0203)', 'payment-form-twice' => 'Bill payment 4 (J-0209)',
            'void-form-twice' => 'void 8 (J-0210)', 'use-form-twice' => 'application 7', 'refund-form-twice' => 'Credit refund 1 (J-0218)', 'record-form-twice' => 'Bill payment 8 (J-0219) and match 21',
        ], array_map(static fn (array $q): string => $q['returns'], array_filter($np, static fn (array $q): bool => $q['outcome'] === 'returns_existing')));
    }

    public function test_nothing_earlier_changed(): void
    {
        $e = self::expected();
        $bank = self::read('LarkspurBank/expected.json');

        foreach (['trial_balances', 'balance_sheets', 'receivables', 'payables', 'retained_earnings'] as $report) {
            $this->assertSame($bank[$report]['2027-09-30'], $e[$report]['2027-09-30'], $report);
        }
        $this->assertTrue($e['earlier_figures']['unchanged']);
        $this->assertSame(['year' => 3791, 'invoicing' => 776, 'expenses' => 2636, 'bank' => 3422], $e['counts']['earlier_figures_compared']);
    }
}
