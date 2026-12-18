<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Tests\TestCase;

/**
 * The invoicing fixture, written before any invoicing code: Larkspur Piano
 * Service's invoices, payments, credit notes, refunds, voids and a write-off,
 * February to April 2027 (a SYNTHETIC business; every name and figure is
 * invented), continuing the ledger fixture in LarkspurYear, which it reads
 * and never changes. Its expected figures (LarkspurInvoicing/expected.json)
 * are what LarkspurInvoicing/expectations.php works out from invoicing.json
 * and LarkspurYear/year.json, so a change to the data cannot leave them stale.
 * The figures worked out by hand (LarkspurInvoicing/WORKED.md) guard the
 * script itself: each is written out here as a number, not read from the
 * script. The shape of invoicing.json is checked here a second time with code
 * of its own. No Books class is used; invoicing does not exist yet.
 */
class LarkspurInvoicingExpectationsTest extends TestCase
{
    private static function input(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurInvoicing/invoicing.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function expected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurInvoicing/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function year(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurYear/year.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_expected_json_is_what_the_script_works_out(): void
    {
        $computed = require base_path('tests/Support/LarkspurInvoicing/expectations.php');
        $json = json_encode($computed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame((string) file_get_contents(base_path('tests/Support/LarkspurInvoicing/expected.json')), $json);
    }

    public function test_the_scripts_own_checks_pass(): void
    {
        // The year posted again equals its expected.json; every entry and the ledger sum to zero; receivables by
        // customer equal open invoices less credit after every event and on every day; every void restores every
        // balance; the equation holds on every day; every report agrees with a second path; each refused attempt
        // breaks exactly the rules it names.
        $checks = self::expected()['checks'];

        $this->assertSame(1555, $checks['total']);
        $this->assertSame([], $checks['failed']);
    }

    public function test_the_input_is_well_formed(): void
    {
        $v = self::input();
        $y = self::year();

        $this->assertStringStartsWith('SYNTHETIC.', $v['about']);
        $this->assertSame(count($y['entries']), $v['continues']['entries_before']);

        // The chart and the contacts come from the year; the new account is new, digits only, an expense.
        $chart = array_column($y['accounts'], null, 'code');
        $contacts = array_column($y['contacts'], null, 'key');
        foreach ($v['setup']['new_accounts'] as $a) {
            $this->assertArrayNotHasKey($a['code'], $chart);
            $this->assertMatchesRegularExpression('/^[0-9]{3,6}$/', $a['code']);
            $this->assertSame('expense', $a['type']);
            $chart[$a['code']] = $a;
        }
        foreach ($v['setup']['customers'] as $c) {
            $this->assertTrue($contacts[$c['contact']]['is_customer']);
            $this->assertSame($c['tax_exempt'], $c['tax_exempt_note'] !== null);
        }
        $customers = array_column($v['setup']['customers'], null, 'contact');
        $items = array_column($v['setup']['items'], null, 'key');
        foreach ($items as $it) {
            $this->assertSame('income', $chart[$it['account']]['type']);
            $this->assertIsInt($it['unit_price']);
        }
        $starts = array_column($v['setup']['tax_rates'], 'starts_on');
        foreach ($v['events'] as $e) {
            if ($e['type'] === 'tax_rate') {
                $starts[] = $e['rate']['starts_on'];
                $this->assertGreaterThanOrEqual(1, $e['rate']['rate_millionths']);
                $this->assertLessThanOrEqual(999999, $e['rate']['rate_millionths']);
            }
        }
        $this->assertSame(count($starts), count(array_unique($starts)));

        // Carried-in invoices: customers', dated before invoicing starts, adding up to the year's receivables the day before.
        $start = $v['setup']['invoicing_start_date'];
        $dayBefore = (new DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
        $yearExpected = json_decode((string) file_get_contents(base_path('tests/Support/LarkspurYear/expected.json')), true, 512, JSON_THROW_ON_ERROR);
        $byCustomer = [];
        $docs = [];
        foreach ($v['setup']['carried_in'] as $ci) {
            $this->assertArrayHasKey($ci['contact'], $customers);
            $this->assertLessThan($start, $ci['issue_date']);
            $this->assertGreaterThan(0, $ci['amount']);
            $byCustomer[$contacts[$ci['contact']]['name']] = ($byCustomer[$contacts[$ci['contact']]['name']] ?? 0) + $ci['amount'];
            $docs[$ci['key']] = 'invoice';
        }
        $this->assertSame($yearExpected['receivables'][$dayBefore]['by_contact'], $byCustomer);

        // Events: keys unique, done in order, dated from the invoicing start; lines well written; every document named exists already.
        $types = ['invoice', 'payment', 'apply_credit', 'refund', 'credit_note', 'void', 'write_off', 'journal', 'tax_rate'];
        $previous = $start;
        $drafts = [];
        $keys = [];
        foreach ($v['events'] as $e) {
            $this->assertArrayNotHasKey($e['key'], $keys);
            $keys[$e['key']] = true;
            $this->assertContains($e['type'], $types);
            $this->assertGreaterThanOrEqual($previous, $e['done_on'], $e['key']);
            $previous = $e['done_on'];
            $this->assertGreaterThanOrEqual($start, $e['date']);
            $this->assertNotSame('', trim($e['what'] ?? ''));
            foreach ($e['lines'] ?? [] as $l) {
                if ($e['type'] === 'journal') {
                    $this->assertIsInt($l['amount']);

                    continue;
                }
                $this->assertMatchesRegularExpression('/^[0-9]{1,10}\.[0-9]{4}$/', $l['quantity']);
                $this->assertIsInt($l['unit_price']);
                $this->assertSame('income', $chart[$l['account']]['type']);
                $this->assertIsBool($l['taxable']);
                if ($l['item'] !== null) {
                    $this->assertSame([$items[$l['item']]['account'], $items[$l['item']]['taxable']], [$l['account'], $l['taxable']]);
                }
            }
            foreach (array_merge($e['applications'] ?? [], isset($e['invoice']) ? [['invoice' => $e['invoice']]] : []) as $a) {
                $this->assertSame('invoice', $docs[$a['invoice']] ?? null, $e['key']);
            }
            if (isset($e['document'])) {
                $this->assertArrayHasKey($e['document'], $docs);
            }
            if (in_array($e['type'], ['payment', 'refund', 'apply_credit'], true)) {
                $this->assertArrayHasKey($e['contact'], $customers);
            }
            if ($e['type'] === 'payment') {
                $this->assertLessThanOrEqual($e['amount'], array_sum(array_column($e['applications'], 'amount')));
            }
            if ($e['type'] === 'invoice') {
                $drafts[] = $e['draft'];
            }
            if ($e['type'] === 'journal') {
                $this->assertSame($v['continues']['journal_drafts_before'] + 1, $e['draft']);
                $this->assertSame(0, array_sum(array_column($e['lines'], 'amount')));
            }
            $docs[$e['key']] = match ($e['type']) {
                'invoice' => 'invoice', 'payment' => 'payment', 'credit_note' => 'credit_note', 'refund' => 'refund', 'write_off' => 'write_off', default => 'other',
            };
        }
        $this->assertSame(range(1, count($drafts)), $drafts);

        // The closes: each after an event, at a month end, made between that event and the next.
        $done = array_column($v['events'], 'done_on', 'key');
        $order = array_keys($done);
        foreach ($v['lock_changes'] as $lc) {
            $this->assertArrayHasKey($lc['after_event'], $done);
            $this->assertSame((new DateTimeImmutable($lc['closed_through']))->format('Y-m-t'), $lc['closed_through']);
            $this->assertGreaterThanOrEqual($done[$lc['after_event']], $lc['changed_on']);
            $next = $order[array_search($lc['after_event'], $order, true) + 1] ?? null;
            if ($next !== null) {
                $this->assertLessThanOrEqual($done[$next], $lc['changed_on']);
            }
        }

        // The attempts that must not post are kept apart; each names what it follows and why it fails.
        $lockKeys = array_column($v['lock_changes'], 'key');
        foreach ($v['not_posted'] as $np) {
            $this->assertArrayNotHasKey($np['key'], $keys);
            $this->assertTrue(isset($done[$np['after']]) || in_array($np['after'], $lockKeys, true), $np['key']);
            $this->assertContains($np['outcome'], ['refused', 'returns_existing']);
            $this->assertSame($np['outcome'] === 'refused', $np['refused_because'] !== []);
            foreach ($np['refused_because'] as $reason) {
                $this->assertNotSame('', $v['conventions']['refusal_reasons'][$reason] ?? '', $np['key']);
            }
        }

        // Every choice the plan left open is stated once in the conventions, and WORKED.md names each.
        $worked = (string) file_get_contents(base_path('tests/Support/LarkspurInvoicing/WORKED.md'));
        foreach (array_keys($v['conventions']) as $k) {
            if ($k !== 'about') {
                $this->assertStringContainsString('(`'.$k.'`)', $worked, $k);
            }
        }
        $this->assertStringContainsString('**SYNTHETIC.**', $worked);

        // No path from any machine in the fixture's files.
        foreach (['invoicing.json', 'expectations.php', 'WORKED.md', 'expected.json'] as $f) {
            $this->assertDoesNotMatchRegularExpression('/[A-Za-z]:[\\\\\/]|\/Users\/|\/home\//', (string) file_get_contents(base_path('tests/Support/LarkspurInvoicing/'.$f)), $f);
        }
    }

    public function test_the_documents_by_hand(): void
    {
        $e = self::expected();
        $inv = array_column($e['invoices'], null, 'number');

        // INV-1045: 2 x 165.00 + 3 x 12.45 = 367.35; tax 37.35 x 8% = 2.988, up to 2.99; total 370.34.
        $this->assertSame([36735, 3735, 299, 37034], [$inv['INV-1045']['subtotal'], $inv['INV-1045']['taxable'], $inv['INV-1045']['tax'], $inv['INV-1045']['total']]);
        $this->assertSame(2 * 16500 + 3 * 1245 + 299, 37034);
        // INV-1046, tax-exempt: 6 x 165.00 + felts 75.00 (exempt sales) = 1,065.00, no tax.
        $this->assertSame([106500, 0, 7500, 0, 106500], [$inv['INV-1046']['subtotal'], $inv['INV-1046']['taxable'], $inv['INV-1046']['exempt'], $inv['INV-1046']['tax'], $inv['INV-1046']['total']]);
        // INV-1047: 2.25 h x 86.67 = 195.0075, so 195.01; part 23.80; tax 1.904, so 1.90; total 220.71.
        $this->assertSame([19501, 2380, 190, 22071], [$inv['INV-1047']['lines'][0]['amount'], $inv['INV-1047']['lines'][1]['amount'], $inv['INV-1047']['tax'], $inv['INV-1047']['total']]);
        // INV-1048 330.00; INV-1049 373.20 (void); INV-1050 208.20; INV-1051 4 x 165.00 - 60.00 = 600.00 on 4010 alone; INV-1052 660.00.
        $this->assertSame([33000, 37320, 20820, 60000, 66000], [$inv['INV-1048']['total'], $inv['INV-1049']['total'], $inv['INV-1050']['total'], $inv['INV-1051']['total'], $inv['INV-1052']['total']]);
        // INV-1053: 2 h x 86.67 = 173.34 + 2 x 9.95 = 19.90; tax 1.592, so 1.59; total 194.83.
        $this->assertSame([19324, 159, 19483], [$inv['INV-1053']['subtotal'], $inv['INV-1053']['tax'], $inv['INV-1053']['total']]);
        // INV-1054, drafted March 30 and issued April 2 at 8.25%: 165.00 + 31.00; tax 2.5575, so 2.56; total 198.56.
        $this->assertSame([82500, 256, 19856], [$inv['INV-1054']['tax_rate_millionths'], $inv['INV-1054']['tax'], $inv['INV-1054']['total']]);
        // CN-0001: the returned part 23.80 and the invoice's whole tax 1.90: 25.70.
        $this->assertSame([2380, 190, 2570, 'INV-1047'], [$e['credit_notes'][0]['subtotal'], $e['credit_notes'][0]['tax'], $e['credit_notes'][0]['total'], $e['credit_notes'][0]['invoice']]);

        // Numbers: 27 new entries J-0112 to J-0138; INV-1045 to INV-1054 and CN-0001, no gap.
        $this->assertSame([112, 27, 139, 'J-0112', 'J-0138'], [$e['counts']['entries_before'], $e['counts']['entries_posted'], $e['counts']['entries'], $e['counts']['first_new_entry'], $e['counts']['last_new_entry']]);
        $this->assertSame(['count' => 10, 'first' => 'INV-1045', 'last' => 'INV-1054'], $e['numbering']['invoice']);
        $this->assertSame(['count' => 1, 'first' => 'CN-0001', 'last' => 'CN-0001'], $e['numbering']['credit_note']);
        $this->assertSame(['J-0112', 'J-0119', 'J-0120', 'J-0121', 'J-0127', 'J-0137', 'J-0138'], [$inv['INV-1045']['entry'], $inv['INV-1049']['entry'], $inv['INV-1049']['void']['entry'], $inv['INV-1050']['entry'], $inv['INV-1048']['void']['entry'], $e['entries'][25]['number'], $e['entries'][26]['number']]);
        $this->assertSame(['invoice' => 10, 'customer_payment' => 10, 'reversal' => 3, 'credit_note' => 1, 'customer_refund' => 1, 'journal' => 1, 'write_off' => 1], $e['counts']['by_kind']);
        // The void of INV-1048 (February 18, in closed books) is dated March 16 and reverses J-0117.
        $by = array_column($e['entries'], null, 'number');
        $this->assertSame(['2027-03-16', 'J-0117', ['type' => 'ledger_entry', 'id' => 118, 'event' => 'reversed']], [$by['J-0127']['date'], $by['J-0127']['reverses'], $by['J-0127']['source']]);
        // The write-off: 194.83 to 6090 Bad debts.
        $this->assertSame([['6090', 19483, 0], ['1200', 0, 19483]], array_map(static fn (array $l): array => [$l['account'], $l['debit'], $l['credit']], $by['J-0138']['lines']));
    }

    public function test_receivables_and_aging_by_hand(): void
    {
        $e = self::expected();

        // January 31: the four carried-in invoices, 2,119.80.
        $this->assertSame(66000 + 79980 + 16500 + 49500, $e['receivables']['2027-01-31']['total']);
        // February 28: Hollis 799.80 + 1,065.00; Okafor 220.71; Lindqvist 208.20; Pinecrest's credit (175.00).
        $this->assertSame(['Hollis Academy of Music' => 186480, 'Tamsin Okafor' => 22071, 'Ravi and Mei Lindqvist' => 20820, 'Pinecrest Senior Living' => -17500], $e['receivables']['2027-02-28']['by_contact']);
        $this->assertSame(211980 + 37034 - 103034 + 106500 + 22071 - 16500 + 33000 - 100000 + 37320 - 37320 + 20820, $e['receivables']['2027-02-28']['total']);
        // March 31: Hollis 299.80 + 1,065.00; Lindqvist 194.83; Pinecrest 155.00.
        $this->assertSame(['Hollis Academy of Music' => 136480, 'Ravi and Mei Lindqvist' => 19483, 'Pinecrest Senior Living' => 15500], $e['receivables']['2027-03-31']['by_contact']);
        // April 30: 1,563.36: Hollis 1,364.80 and Okafor 198.56.
        $this->assertSame(['Hollis Academy of Music' => 136480, 'Tamsin Okafor' => 19856], $e['receivables']['2027-04-30']['by_contact']);
        $this->assertSame(156336, 136480 + 19856);
        // Aging on April 30: current 198.56; 31 to 60 days 1,065.00; 61 to 90 days 299.80 (exactly 90 days past due).
        $t = $e['aging']['2027-04-30']['totals'];
        $this->assertSame([19856, 0, 106500, 29980, 0, 0, 156336], [$t['current'], $t['1-30'], $t['31-60'], $t['61-90'], $t['over-90'], $t['credit'], $t['total']]);
        $this->assertSame(90, array_column($e['aging']['2027-04-30']['invoices'], 'days_past_due', 'number')['1042']);
        // Aging on March 31 and February 28.
        $this->assertSame([15500 + 19483, 106500, 29980], [$e['aging']['2027-03-31']['totals']['current'], $e['aging']['2027-03-31']['totals']['1-30'], $e['aging']['2027-03-31']['totals']['31-60']]);
        $this->assertSame([106500 + 22071 + 20820, 79980, -17500], [$e['aging']['2027-02-28']['totals']['current'], $e['aging']['2027-02-28']['totals']['1-30'], $e['aging']['2027-02-28']['totals']['credit']]);
        // Pinecrest's credit: 175.00 kept on February 20; 505.00 once INV-1048's 330.00 is released on March 16; used on March 20.
        $daily = $e['receivables_by_day'];
        $this->assertSame([-17500, -50500, 15500], [$daily['2027-02-20']['by_customer']['Pinecrest Senior Living'], $daily['2027-03-16']['by_customer']['Pinecrest Senior Living'], $daily['2027-03-20']['by_customer']['Pinecrest Senior Living']]);
        // Westbrook's duplicate payment: a credit of 600.00 from March 19 until the refund of March 24.
        $this->assertSame([-60000, -60000, null], [$daily['2027-03-19']['by_customer']['Westbrook Community Choir'], $daily['2027-03-23']['by_customer']['Westbrook Community Choir'], $daily['2027-03-24']['by_customer']['Westbrook Community Choir'] ?? null]);
        // Statements: Westbrook from 660.00 to 0.00; Pinecrest from 495.00 to 0.00, its lowest (505.00) after the void.
        $this->assertSame([66000, 0], [$e['statements']['Westbrook Community Choir']['balance_before'], $e['statements']['Westbrook Community Choir']['balance_after']]);
        $this->assertSame([49500, -50500, 0], [$e['statements']['Pinecrest Senior Living']['balance_before'], min(array_column($e['statements']['Pinecrest Senior Living']['lines'], 'balance')), $e['statements']['Pinecrest Senior Living']['balance_after']]);
        // Statuses on April 30.
        $s = $e['invoice_status']['2027-04-30'];
        $this->assertSame(['overdue', 'void', 'void', 'written_off', 'open', 'paid'], [$s['INV-1046']['status'], $s['INV-1048']['status'], $s['INV-1049']['status'], $s['INV-1053']['status'], $s['INV-1054']['status'], $s['INV-1052']['status']]);
    }

    public function test_reports_by_hand(): void
    {
        $e = self::expected();
        $is = $e['income_statements'];

        // Net income from these documents: February 2,186.16, March 1,099.44, April 1.17; together 3,286.77.
        $this->assertSame([218616, 109944, 117, 328677], [$is['2027-02']['net_income'], $is['2027-03']['net_income'], $is['2027-04']['net_income'], $is['2027-02-to-04']['net_income']]);
        $this->assertSame(328677, 218616 + 109944 + 117);
        // Income February to April: 4010 2,910.00, 4020 368.35, 4030 203.25; bad debts 194.83.
        $this->assertSame([291000, 36835, 20325], array_column($is['2027-02-to-04']['income'], 'amount'));
        $this->assertSame(291000 + 36835 + 20325 - 19483, 328677);
        // The first quarter, January's rent from the year: -850.00 + 2,186.16 + 1,099.44 = 2,435.60.
        $this->assertSame(-85000 + 218616 + 109944, $is['2027-Q1']['net_income']);
        // March's parts: 19.90 sold less 23.80 credited.
        $this->assertSame(1990 - 2380, array_column($is['2027-03']['income'], 'amount', 'code')['4030']);
        // Trial balances: 55,451.61, 56,550.74 and 56,741.52 each side.
        foreach (['2027-02-28' => 5545161, '2027-03-31' => 5655074, '2027-04-30' => 5674152] as $d => $t) {
            $this->assertSame([$t, $t], [$e['trial_balances'][$d]['debit_total'], $e['trial_balances'][$d]['credit_total']]);
        }
        // April 30: assets 25,886.69 = liabilities 4,409.70 + equity 21,476.99.
        $bs = $e['balance_sheets']['2027-04-30'];
        $this->assertSame([2588669, 440970, 2147699], [$bs['total_assets'], $bs['total_liabilities'], $bs['total_equity']]);
        $this->assertSame(470243 + 384577 + 608513 + 156336 + 1500000 - 531000, $bs['total_assets']);
        $this->assertSame(1819022 + 328677, $bs['total_equity']);
        // Checking up 3,845.77 over the period.
        $this->assertSame(103034 + 16500 + 100000 + 50000 + 19501 + 20820 + 60000 + 60000 - 60000 + 15500 - 15500 + 15500 - 778, 384577);
        $this->assertSame(470243 + 384577, $e['ledgers']['2027-02-01 to 2027-04-30']['1010']['balance_after']);
        $this->assertCount(89, $e['equation_by_day']['days']);
        $this->assertSame([2588669, 440970, 2147699], $e['equation_by_day']['days']['2027-04-30']);
    }

    public function test_sales_tax_and_the_cash_basis_by_hand(): void
    {
        $e = self::expected();
        $t = $e['sales_tax'];

        // The first quarter: 2.99 + 1.90 + 3.20 - 3.20 + 3.20 + 1.59 - 1.90 = 7.78, what J-0137 pays over.
        $this->assertSame(299 + 190 + 320 - 320 + 320 + 159 - 190, $t['2027-Q1']['net']['tax']);
        $this->assertSame(778, $t['2027-Q1']['account_moved_by_documents']);
        $this->assertSame([['entry' => 'J-0110', 'date' => '2027-01-20', 'memo' => 'Sales tax for October to December 2026', 'amount' => -5200]], $t['2027-Q1']['other_entries']);
        // April: 2.56 at 8.25%, still owed; the 7.78 paid named as the other movement.
        $this->assertSame([256, 82500, -778], [$t['2027-04']['net']['tax'], $t['2027-04']['by_rate'][0]['rate_millionths'], $t['2027-04']['account_moved_by_other_entries']]);
        // Exempt sales: Hollis's felts, 75.00, in February.
        $this->assertSame(7500, $t['2027-02']['net']['exempt']);

        // The cash basis: February 660.00 tuning (INV-1045, INV-1048) and 37.35 parts; March 940.00 tuning
        // (-330.00 released, 165.00, 600.00, 505.00), 195.01 labor, 40.00 parts; April 155.00 tuning.
        $c = $e['cash_basis']['periods'];
        $this->assertSame(['4010' => 66000, '4030' => 3735], $c['2027-02']['income']);
        $this->assertSame(['4010' => -33000 + 16500 + 60000 + 50500, '4020' => 19501, '4030' => 4000], $c['2027-03']['income']);
        $this->assertSame(['4010' => 15500], $c['2027-04']['income']);
        // Carried-in receipts 660.00 + 165.00 + 495.00 in February, 500.00 in March; deposits +175.00, then -175.00.
        $this->assertSame([132000, 50000, 17500, -17500], [$c['2027-02']['received_on_carried_in'], $c['2027-03']['received_on_carried_in'], $c['2027-02']['customer_deposits_change'], $c['2027-03']['customer_deposits_change']]);
        // Each month adds up to the money from customers.
        $this->assertSame(66000 + 3735 + 299 + 132000 + 17500, $c['2027-02']['cash_from_customers']);
        $this->assertSame(103034 + 16500 + 100000, 219534);
    }

    public function test_refusals_and_the_year_by_hand(): void
    {
        $e = self::expected();
        $np = array_column($e['not_posted'], null, 'key');

        $this->assertCount(14, $np);
        $this->assertSame(['date_in_closed_books'], $np['issue-into-closed']['refused_because']);
        $this->assertSame('2027-02-28', $np['issue-into-closed']['closed_through_then']);
        $this->assertSame(['date_in_closed_books'], $np['payment-into-closed']['refused_because']);
        $this->assertSame(['application_before_document_date', 'date_in_closed_books'], $np['apply-credit-closed-date']['refused_because']);
        $this->assertSame(['application_over_open_balance'], $np['over-open-balance']['refused_because']);
        $this->assertSame(['credit_note_over_invoice'], $np['credit-note-over-invoice']['refused_because']);
        $this->assertSame(['credit_note_names_invoice'], $np['void-while-credit-note']['refused_because']);
        $this->assertSame(['write_off_stands'], $np['void-while-written-off']['refused_because']);
        $this->assertSame(['leftover_not_kept_as_credit'], $np['leftover-not-ticked']['refused_because']);
        $this->assertSame(['refund_over_credit'], $np['refund-over-credit']['refused_because']);
        $this->assertSame(['credit_below_zero'], $np['void-refunded-payment']['refused_because']);
        $this->assertSame(['total_not_above_zero'], $np['zero-total']['refused_because']);
        $this->assertSame(['journal_to_receivables'], $np['journal-to-receivables']['refused_because']);
        $this->assertSame(['INV-1045', 'payment 1 (J-0113)'], [$np['issue-twice']['returns'], $np['payment-form-twice']['returns']]);

        // The year is untouched: January 31, 2027 here is the year's own figure, and the carried-in check is zero for every customer.
        $year = json_decode((string) file_get_contents(base_path('tests/Support/LarkspurYear/expected.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($year['trial_balances']['2027-01-31'], $e['trial_balances']['2027-01-31']);
        $this->assertSame($year['balance_sheets']['2027-01-31'], $e['balance_sheets']['2027-01-31']);
        $this->assertSame([0, 0, 0, 0, 0], array_values(array_column($e['carried_in_check']['by_customer'], 'difference')));
        $this->assertSame(11492, $e['counts']['year_figures_compared']);
    }
}
