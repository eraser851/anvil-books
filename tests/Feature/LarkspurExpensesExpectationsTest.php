<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Tests\TestCase;

/**
 * The expenses fixture, written before any expenses code: Larkspur Piano
 * Service's money out, May to July 2027 (a SYNTHETIC business; every name and
 * figure is invented), continuing the ledger fixture in LarkspurYear and the
 * invoicing fixture in LarkspurInvoicing, which it reads and never changes.
 * Its expected figures (LarkspurExpenses/expected.json) are what
 * LarkspurExpenses/expectations.php works out from expenses.json and the two
 * earlier inputs, so a change to the data cannot leave them stale. The figures
 * worked out by hand (LarkspurExpenses/WORKED.md) guard the script itself:
 * each is written out here as a number, not read from the script. The shape
 * of expenses.json is checked here a second time with code of its own. No
 * Books class is used; expenses do not exist yet.
 */
class LarkspurExpensesExpectationsTest extends TestCase
{
    private static function input(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurExpenses/expenses.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function expected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurExpenses/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function invoicing(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurInvoicing/invoicing.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function year(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurYear/year.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_expected_json_is_what_the_script_works_out(): void
    {
        $computed = require base_path('tests/Support/LarkspurExpenses/expectations.php');
        $json = json_encode($computed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame((string) file_get_contents(base_path('tests/Support/LarkspurExpenses/expected.json')), $json);
    }

    public function test_the_scripts_own_checks_pass(): void
    {
        // The year and invoicing posted again equal their expected.json up to April 30, 2027; every entry and the
        // ledger sum to zero; every document's entry is worked back to the document; every void restores every
        // balance; every bank and card account moves by exactly its documents each day; the equation holds on every
        // day; every report agrees with a second path; each refused attempt breaks exactly the rules it names.
        $checks = self::expected()['checks'];

        $this->assertSame(1724, $checks['total']);
        $this->assertSame([], $checks['failed']);
    }

    public function test_the_input_is_well_formed(): void
    {
        $x = self::input();
        $v = self::invoicing();
        $y = self::year();

        $this->assertStringStartsWith('SYNTHETIC.', $x['about']);
        $this->assertSame(count($y['entries']) + 29, $x['continues']['entries_before']);
        $this->assertSame('2027-05-01', $x['setup']['date']);

        // The chart: the year's, invoicing's 6090 and six new expense accounts, new codes, digits only.
        $chart = array_column($y['accounts'], null, 'code');
        foreach ($v['setup']['new_accounts'] as $a) {
            $chart[$a['code']] = $a;
        }
        foreach ($x['setup']['new_accounts'] as $a) {
            $this->assertArrayNotHasKey($a['code'], $chart);
            $this->assertMatchesRegularExpression('/^[0-9]{4}$/', $a['code']);
            $this->assertSame(['expense', 'expense', '2027-05-01'], [$a['type'], $a['subtype'], $a['added_on']]);
            $chart[$a['code']] = $a;
        }
        $this->assertCount(40, $chart);
        $contacts = array_column($y['contacts'], null, 'key');
        foreach ($x['setup']['new_vendors'] as $c) {
            $this->assertArrayNotHasKey($c['key'], $contacts);
            $this->assertSame([true, false], [$c['is_vendor'], $c['is_customer']]);
            $contacts[$c['key']] = $c;
        }
        foreach ($x['setup']['default_accounts'] as $da) {
            $this->assertTrue($contacts[$da['vendor']]['is_vendor']);
            $this->assertNotContains($chart[$da['account']]['subtype'], ['bank', 'credit_card']);
        }
        $money = static fn (string $code): bool => in_array($chart[$code]['subtype'] ?? null, ['bank', 'credit_card'], true);

        // Events: keys unique, done in order, dated from May 1; each document's lines add up to its amount, in cents, none zero.
        $types = ['expense', 'vendor_refund', 'sales_tax_payment', 'transfer', 'void', 'receipt', 'invoice', 'payment', 'journal'];
        $previous = $x['setup']['date'];
        $keys = [];
        $docs = [];
        $files = array_column($x['files'], null, 'key');
        foreach ($x['events'] as $e) {
            $this->assertArrayNotHasKey($e['key'], $keys);
            $keys[$e['key']] = true;
            $this->assertContains($e['type'], $types);
            $this->assertGreaterThanOrEqual($previous, $e['done_on'], $e['key']);
            $previous = $e['done_on'];
            $this->assertGreaterThanOrEqual('2027-05-01', $e['date']);
            $this->assertLessThanOrEqual($e['done_on'], $e['date']);
            if (in_array($e['type'], ['expense', 'vendor_refund', 'sales_tax_payment'], true)) {
                $this->assertTrue($money($e['type'] === 'vendor_refund' ? $e['paid_into'] : $e['paid_from']), $e['key']);
                $sum = $e['tax_paid_over'] ?? 0;
                foreach ($e['lines'] as $l) {
                    $this->assertIsInt($l['amount']);
                    $this->assertNotSame(0, $l['amount']);
                    $this->assertFalse($money($l['account']), $e['key']);
                    $sum += $l['amount'];
                }
                $this->assertSame($e['amount'], $sum, $e['key']);
                $this->assertGreaterThan(0, $e['amount']);
                if ($e['type'] !== 'expense') {
                    $this->assertArrayHasKey($e['vendor'], $contacts);
                }
                foreach ($e['receipts'] ?? [] as $f) {
                    $this->assertArrayHasKey($f, $files);
                }
                if (isset($e['copied_from'])) {
                    $this->assertSame('expense', $docs[$e['copied_from']] ?? null);
                }
                if (isset($e['refunds'])) {
                    $this->assertSame('expense', $docs[$e['refunds']] ?? null);
                }
                $docs[$e['key']] = 'expense';
            }
            if ($e['type'] === 'transfer') {
                $this->assertTrue($money($e['from']) && $money($e['to']) && $e['from'] !== $e['to']);
                $docs[$e['key']] = 'transfer';
            }
            if ($e['type'] === 'void' || $e['type'] === 'receipt') {
                $this->assertArrayHasKey($e['document'], $docs);
            }
            if ($e['type'] === 'journal') {
                $this->assertSame($x['continues']['journal_drafts_before'] + 1, $e['draft']);
                $this->assertSame(0, array_sum(array_column($e['lines'], 'amount')));
            }
            if ($e['type'] === 'invoice') {
                $docs[$e['key']] = 'invoice';
            }
        }
        $this->assertCount(34, $x['events']);

        // The files are described, not stored: one over 10 MB, one whose bytes are not its name's kind.
        $this->assertSame(12582912, $files['big-scan']['size_bytes']);
        $this->assertSame(['receipt.pdf', 'text'], [$files['text-as-pdf']['name'], $files['text-as-pdf']['kind_in_bytes']]);

        // The closes: after an event, at a month end.
        $done = array_column($x['events'], 'done_on', 'key');
        foreach ($x['lock_changes'] as $lc) {
            $this->assertArrayHasKey($lc['after_event'], $done);
            $this->assertSame((new DateTimeImmutable($lc['closed_through']))->format('Y-m-t'), $lc['closed_through']);
            $this->assertGreaterThanOrEqual($done[$lc['after_event']], $lc['changed_on']);
        }
        $this->assertSame(['2027-04-30', '2027-05-31', '2027-06-30'], array_column($x['lock_changes'], 'closed_through'));

        // The attempts that must not post: each names what it follows and why it fails.
        $lockKeys = array_column($x['lock_changes'], 'key');
        foreach ($x['not_posted'] as $np) {
            $this->assertArrayNotHasKey($np['key'], $keys);
            $this->assertTrue(isset($done[$np['after']]) || in_array($np['after'], $lockKeys, true), $np['key']);
            $this->assertContains($np['outcome'], ['refused', 'returns_existing']);
            $this->assertSame($np['outcome'] === 'refused', $np['refused_because'] !== []);
            foreach ($np['refused_because'] as $reason) {
                $this->assertNotSame('', $x['conventions']['refusal_reasons'][$reason] ?? '', $np['key']);
            }
        }

        // Every choice the plan left open is stated once in the conventions, and WORKED.md names each.
        $worked = (string) file_get_contents(base_path('tests/Support/LarkspurExpenses/WORKED.md'));
        foreach (array_keys($x['conventions']) as $k) {
            if ($k !== 'about') {
                $this->assertStringContainsString('(`'.$k.'`)', $worked, $k);
            }
        }
        $this->assertStringContainsString('**SYNTHETIC.**', $worked);
        $this->assertStringContainsString('## Choices the plan left open', $worked);

        // No path from any machine in the fixture's files.
        foreach (['expenses.json', 'expectations.php', 'WORKED.md', 'expected.json'] as $f) {
            $this->assertDoesNotMatchRegularExpression('/[A-Za-z]:[\\\\\/]|\/Users\/|\/home\//', (string) file_get_contents(base_path('tests/Support/LarkspurExpenses/'.$f)), $f);
        }
    }

    public function test_the_documents_by_hand(): void
    {
        $e = self::expected();
        $by = array_column($e['entries'], null, 'number');
        $docs = array_column($e['expenses'], null, 'label');
        $lines = static fn (string $n): array => array_map(static fn (array $l): array => [$l['account'], $l['debit'], $l['credit']], $by[$n]['lines']);

        // Numbers: 33 new entries J-0141 to J-0173; 21 expense rows; 4 transfers; voids 4 and 5; INV-1055 to INV-1057.
        $this->assertSame([141, 33, 174, 'J-0141', 'J-0173'], [$e['counts']['entries_before'], $e['counts']['entries_posted'], $e['counts']['entries'], $e['counts']['first_new_entry'], $e['counts']['last_new_entry']]);
        $this->assertSame([21, ['expense' => 19, 'vendor_refund' => 1, 'sales_tax_payment' => 1], 2, 4, 2, 3, 21, 17], [$e['counts']['expense_rows'], $e['counts']['expense_rows_by_kind'], $e['counts']['copies'], $e['counts']['transfers'], $e['counts']['voids'], $e['counts']['receipts'], $e['counts']['not_posted'], $e['counts']['not_posted_refused']]);
        $this->assertSame(['expense' => 19, 'transfer' => 4, 'invoice' => 3, 'vendor_refund' => 1, 'customer_payment' => 2, 'reversal' => 2, 'sales_tax_payment' => 1, 'journal' => 1], $e['counts']['by_kind']);
        $this->assertSame(['INV-1055', 'INV-1057'], $e['numbering']['invoice']['this_period']);
        $this->assertSame([[4, 5], [16, 18], [13, 14]], [$e['numbering']['void_ids'], $e['numbering']['invoice_ids'], $e['numbering']['customer_payment_ids']]);

        // Cedar Lane, May 3: 1,087.75 = rent 850.00 + December's bill 237.75 on payables; the money line first, the vendor on every line.
        $this->assertSame([['1010', 0, 108775], ['6010', 85000, 0], ['2100', 23775, 0]], $lines('J-0141'));
        $this->assertSame(['Cedar Lane Properties'], array_values(array_unique(array_column($by['J-0141']['lines'], 'contact'))));
        $this->assertSame(['type' => 'expense', 'id' => 1, 'event' => 'paid'], $by['J-0141']['source']);
        // Keyline's tool, May 10: 418.60 = 349.00 to tools + 69.60 of parts; refunded 69.60 into the card on May 24.
        $this->assertSame([['2010', 0, 41860], ['1500', 34900, 0], ['5010', 6960, 0]], $lines('J-0144'));
        $this->assertSame([['2010', 6960, 0], ['5010', 0, 6960]], $lines('J-0149'));
        $this->assertSame(['Expense 4', ['type' => 'vendor_refund', 'id' => 7, 'event' => 'refunded']], [$docs['Refund 7']['refunds'], $by['J-0149']['source']]);
        // The loan, June 2: 3,645.15 x 0.5% = 18.22575, so 18.23 interest; 331.77 principal.
        $this->assertSame([['1010', 0, 35000], ['8510', 1823, 0], ['2700', 33177, 0]], $lines('J-0155'));
        $this->assertSame(35000 - 1823, 33177);
        // Void and copy in open books: Expense 13 of June 3 voided June 4 (J-0157), copied as Expense 14 dated June 3.
        $this->assertSame(['2027-06-04', 'J-0156'], [$by['J-0157']['date'], $by['J-0157']['reverses']]);
        $this->assertSame(['2027-06-03', 'Expense 13', [['1010', 0, 7510], ['6030', 7510, 0]]], [$docs['Expense 14']['date'], $docs['Expense 14']['copied_from'], $lines('J-0158')]);
        // Void and copy from closed books: the fuel of May 26 voided July 2, copied dated July 2 to owner's draws, no vendor.
        $this->assertSame(['2027-07-02', 'J-0150', '2027-07-02', null], [$by['J-0166']['date'], $by['J-0166']['reverses'], $docs['Expense 18']['date'], $docs['Expense 18']['vendor']]);
        $this->assertSame([['2010', 0, 4800], ['3020', 4800, 0]], $lines('J-0167'));
        // Payroll, July 6: 900.00 + 68.85 + 43.65 = 1,012.50.
        $this->assertSame([['1010', 0, 101250], ['6200', 90000, 0], ['6210', 6885, 0], ['6220', 4365, 0]], $lines('J-0168'));
        // The negative line, July 12: 140.00 - 15.00 = 125.00, two lines on 5010, never netted.
        $this->assertSame([['2010', 0, 12500], ['5010', 14000, 0], ['5010', 0, 1500]], $lines('J-0170'));
        // The tax payment, July 15: 6.69 = 5.04 paid over (2.56 + 2.48) + 1.65 (8.25% of 20.00).
        $this->assertSame([['1010', 0, 669], ['2200', 504, 0], ['7010', 165, 0]], $lines('J-0171'));
        $this->assertSame([256 + 248, 165], [504, intdiv(2000 * 825 + 5000, 10000)]);
        // INV-1055: 330.00 + 30.00; tax 2.475, so 2.48; total 362.48. INV-1056 exempt, 350.00. INV-1057 660.00.
        $inv = array_column($e['invoices'], null, 'number');
        $this->assertSame([248, 36248, 0, 2000, 35000, 66000], [$inv['INV-1055']['tax'], $inv['INV-1055']['total'], $inv['INV-1056']['tax'], $inv['INV-1056']['exempt'], $inv['INV-1056']['total'], $inv['INV-1057']['total']]);
        // The transfers pay the card's month-end balances: 239.29, 579.40, 175.35.
        $this->assertSame([23929, 150000, 57940, 17535], array_column($e['transfers'], 'amount'));
        // The receipts: Keyline's PDF, Pellbrook's PDF the next day, Ashgrove's photo drawn again without its location data.
        $this->assertSame([['Expense 4', 'application/pdf', false], ['Expense 5', 'application/pdf', false], ['Expense 6', 'image/jpeg', true]], array_map(static fn (array $r): array => [$r['document'], $r['media_type'], $r['drawn_again']], $e['receipts']));
        $this->assertSame([false, false, false], array_column($e['receipts'], 'location_data_stored'));
    }

    public function test_balances_by_hand(): void
    {
        $e = self::expected();
        $tb = static function (array $t): array {
            $out = [];
            foreach ($t['rows'] as $r) {
                $out[$r['code']] = $r['debit'] - $r['credit'];
            }

            return $out;
        };

        // Checking at the month ends: 5,274.21, 5,282.19, 4,897.65.
        $this->assertSame(934820 - 108775 - 28495 - 23929 - 45000 - 200000 - 1200, 527421);
        $this->assertSame(527421 - 85000 + 36248 - 35000 - 7510 + 7510 - 7510 + 150000 - 57940, 528219);
        $this->assertSame(528219 - 85000 - 101250 + 66000 - 669 + 100000 - 17535, 489765);
        foreach (['2027-05-31' => 527421, '2027-06-30' => 528219, '2027-07-31' => 489765] as $d => $b) {
            $this->assertSame($b, $tb($e['trial_balances'][$d])['1010']);
        }
        // July 31: savings 4,585.13; receivables 1,113.36; tools 15,349.00; card 125.00 owed; payables and sales tax gone;
        // van loan 3,313.38; capital 4,000.00; draws 26,548.00.
        $j = $tb($e['trial_balances']['2027-07-31']);
        $this->assertSame([458513, 111336, 1534900, -12500, -331338, -400000, 2654800], [$j['1020'], $j['1200'], $j['1500'], $j['2010'], $j['2700'], $j['3010'], $j['3020']]);
        $this->assertArrayNotHasKey('2100', $j);
        $this->assertArrayNotHasKey('2200', $j);
        $this->assertSame(['Hollis Academy of Music' => 91480, 'Tamsin Okafor' => 19856], $e['receivables']['2027-07-31']['by_contact']);
        $this->assertSame([0, []], [$e['payables']['2027-07-31']['total'], $e['payables']['2027-07-31']['by_contact']]);
        // Trial balances: 56,921.41, 57,195.59 and 58,140.20 each side.
        foreach (['2027-05-31' => 5692141, '2027-06-30' => 5719559, '2027-07-31' => 5814020] as $d => $t) {
            $this->assertSame([$t, $t], [$e['trial_balances'][$d]['debit_total'], $e['trial_balances'][$d]['credit_total']]);
        }
        // July 31: assets 20,635.14 = liabilities 3,438.38 + equity 17,196.76.
        $bs = $e['balance_sheets']['2027-07-31'];
        $this->assertSame([2063514, 343838, 1719676, -79546], [$bs['total_assets'], $bs['total_liabilities'], $bs['total_equity'], $bs['net_income_this_year']]);
        $this->assertSame(489765 + 458513 + 111336 + 1534900 - 531000, $bs['total_assets']);
        $this->assertSame(12500 + 331338, $bs['total_liabilities']);
        // The card by day: 579.40 on May 31, 175.35 on June 30, unchanged by the void and copy of July 2, 125.00 on July 31.
        $card = $e['card_balance_by_day']['2010'];
        $this->assertSame([23929, 57940, 17535, 17535, 12500], [$card['2027-04-30'], $card['2027-05-31'], $card['2027-06-30'], $card['2027-07-02'], $card['2027-07-31']]);
        $this->assertSame(23929 + 6240 + 41860 + 12000 - 23929 - 6960 + 4800, 57940);
        $this->assertCount(92, $e['equation_by_day']['days']);
        $this->assertSame([2063514, 343838, 1719676], $e['equation_by_day']['days']['2027-07-31']);
    }

    public function test_income_and_money_out_by_hand(): void
    {
        $e = self::expected();
        $is = $e['income_statements'];

        // Net income: May -1,182.40, June -108.68, July -1,941.15; together -3,232.23.
        $this->assertSame([-118240, -10868, -194115, -323223], [$is['2027-05']['net_income'], $is['2027-06']['net_income'], $is['2027-07']['net_income'], $is['2027-05-to-07']['net_income']]);
        $this->assertSame(36000 - 154240, -118240);
        $this->assertSame(101000 - 5535 - 104510 - 1823, -10868);
        $this->assertSame(-12500 - 181615, -194115);
        // May to July: income 1,370.00; cost of sales 180.35; expenses 4,403.65; interest 18.23.
        $p = $is['2027-05-to-07'];
        $this->assertSame([137000, 18035, 440365, 1823], [$p['total_income'], $p['total_cost_of_sales'], $p['total_expenses'], $p['total_other_expenses']]);
        $this->assertSame(['6010' => 255000, '6030' => 13750, '6040' => 1200, '6100' => 45000, '6120' => 24000, '6200' => 90000, '6210' => 6885, '6220' => 4365, '7010' => 165], array_column($p['expenses'], 'amount', 'code'));
        $this->assertSame(6240 + 4800 + 7510 - 4800, 13750);
        // July's fuel is -48.00, from the void of a May charge.
        $this->assertSame(-4800, array_column($is['2027-07']['expenses'], 'amount', 'code')['6030']);
        // The second quarter: April's 1.17 with May and June.
        $this->assertSame(117 - 118240 - 10868, $is['2027-Q2']['net_income']);

        // Money out, voids hidden: May 4,366.10, June 1,450.45, July 2,042.19.
        $this->assertSame(['2027-05' => 436610, '2027-06' => 145045, '2027-07' => 204219], $e['money_out']);
        $this->assertSame(108775 + 28495 + 6240 + 41860 + 12000 + 45000 - 6960 + 200000 + 1200, 436610);
        $may = $e['expenses_list']['2027-05'];
        $this->assertSame(['Ashgrove Accounting' => 45000, 'Cedar Lane Properties' => 108775, 'Corliss Fuel and Auto' => 6240, 'Keyline Parts Supply' => 63395, 'Northgate Savings Bank' => 1200, 'Pellbrook Hosting' => 12000, 'No vendor' => 200000], $may['by_vendor']);
        $this->assertSame(['1010 Checking' => 383470, '2010 Credit card' => 53140], $may['by_paid_from']);
        $this->assertSame([['Expense 8'], ['Expense 13'], []], [$may['voids_hidden'], $e['expenses_list']['2027-06']['voids_hidden'], $e['expenses_list']['2027-07']['voids_hidden']]);
        $this->assertCount(28, $e['expenses_csv']);

        // Paid to vendors, 2027: documents only, by bank and by card; January's rent by journal entry is not counted.
        $rows = $e['paid_to_vendors']['2027']['rows'];
        $this->assertSame([278775, 0], [$rows['Cedar Lane Properties']['by_bank'], $rows['Cedar Lane Properties']['by_card']]);
        $this->assertSame([28495, 52935], [$rows['Keyline Parts Supply']['by_bank'], $rows['Keyline Parts Supply']['by_card']]);
        $this->assertSame([7510, 6240], [$rows['Corliss Fuel and Auto']['by_bank'], $rows['Corliss Fuel and Auto']['by_card']]);
        $this->assertSame([24000, 45000, 36200, 101250, 669], [$rows['Pellbrook Hosting']['by_card'], $rows['Ashgrove Accounting']['by_bank'], $rows['Northgate Savings Bank']['by_bank'], $rows['Fernhill Payroll Services']['by_bank'], $rows['Brindlewick Revenue Office']['by_bank']]);
        $this->assertSame([200000, 4800], [$rows['No vendor']['by_bank'], $rows['No vendor']['by_card']]);
        $this->assertSame('No vendor', array_key_last($rows));
        $this->assertSame(['by_bank' => 697899, 'by_card' => 87975, 'total' => 785874], $e['paid_to_vendors']['2027']['totals']);
        $this->assertSame([], $e['paid_to_vendors']['2026']['rows']);
        // Keyline's page: 349.00 tools, 284.95 payables, 180.35 parts.
        $this->assertSame(['1500 Tools and equipment' => 34900, '2100 Accounts payable' => 28495, '5010 Parts used' => 18035], $e['vendor_pages']['Keyline Parts Supply']['totals_by_account']);
    }

    public function test_sales_tax_and_refusals_by_hand(): void
    {
        $e = self::expected();
        $t = $e['sales_tax'];

        // The second quarter: taxable 61.00 (31.00 + 30.00), exempt 20.00, non-taxable 1,485.00, tax 2.56 + 2.48 = 5.04.
        $this->assertSame(['taxable' => 6100, 'exempt' => 2000, 'non_taxable' => 16500 + 33000 + 33000 + 66000, 'tax' => 256 + 248], $t['2027-Q2']['net']);
        // Paid over by its own date: none in the quarter, 5.04 in July.
        $this->assertSame([0, 504], [$t['2027-Q2']['paid_over_total'], $t['2027-07']['paid_over_total']]);
        $this->assertSame([778, 504, -778], [$t['2027-Q2']['balance_before'], $t['2027-Q2']['account_check']['balance'], $t['2027-Q2']['account_moved_by_other_entries']]);
        // The account check on July 31: 12.82 charged by documents from the books' start, less 5.04 paid over, less 7.78 of other entries.
        $c = $t['2027-04-to-07']['account_check'];
        $this->assertSame([299 + 190 + 320 - 320 + 320 + 159 - 190 + 256 + 248, 504, -778, 0, true], [$c['charged_by_documents'], $c['paid_over'], $c['other_entries'], $c['balance'], $c['agrees']]);

        $np = array_column($e['not_posted'], null, 'key');
        $this->assertCount(21, $np);
        $this->assertSame(['lines_not_equal_amount'], $np['lines-short-by-a-cent']['refused_because']);
        $this->assertSame(['retired_account'], $np['line-on-retired-6110']['refused_because']);
        $this->assertSame(['refund_over_expense'], $np['refund-over-expense']['refused_because']);
        $this->assertSame(['refund_names_expense'], $np['void-tool-while-refunded']['refused_because']);
        $this->assertSame([['account_not_allowed_on_expense'], ['tax_form']], [$np['line-on-sales-tax-payable']['refused_because'], $np['line-on-sales-tax-payable']['account_reasons']]);
        $this->assertSame(['receivables'], $np['line-on-receivables']['account_reasons']);
        $this->assertSame(['transfer'], $np['line-on-the-paying-bank']['account_reasons']);
        $this->assertSame(['account_not_money'], $np['paid-from-bank-fees']['refused_because']);
        $this->assertSame(['payables_needs_vendor'], $np['payables-without-vendor']['refused_because']);
        $this->assertSame(['zero_line'], $np['zero-line']['refused_because']);
        $this->assertSame(['already_void'], $np['void-again-other-reason']['refused_because']);
        $this->assertSame([['date_in_closed_books'], '2027-05-31'], [$np['expense-into-closed']['refused_because'], $np['expense-into-closed']['closed_through_then']]);
        $this->assertSame([['date_in_closed_books'], '2027-05-31'], [$np['void-into-closed']['refused_because'], $np['void-into-closed']['closed_through_then']]);
        $this->assertSame(['transfer_same_account'], $np['transfer-to-itself']['refused_because']);
        $this->assertSame(['tax_payment_over_payable'], $np['tax-all-on-payable']['refused_because']);
        $this->assertSame(['receipt_kind'], $np['receipt-text-as-pdf']['refused_because']);
        $this->assertSame(['receipt_too_large'], $np['receipt-12mb-scan']['refused_because']);
        $this->assertSame(['Expense 15 (J-0160)', 'receipt 2', 'receipt 2', 'void 4 (J-0157)'], [$np['expense-form-twice']['returns'], $np['receipt-form-twice']['returns'], $np['same-file-again']['returns'], $np['void-form-twice']['returns']]);
        foreach ($np as $a) {
            $this->assertSame($a['refused_because'], $a['applying_it_would_break'], $a['key']);
        }

        // Invoicing is untouched: April 30, 2027 here is invoicing's own figure.
        $inv = json_decode((string) file_get_contents(base_path('tests/Support/LarkspurInvoicing/expected.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($inv['trial_balances']['2027-04-30']['debit_total'], 5674152);
        $this->assertSame(['year' => 3839, 'invoicing' => 3113], $e['counts']['earlier_figures_compared']);
    }
}
