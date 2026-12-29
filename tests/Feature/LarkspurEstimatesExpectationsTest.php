<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The estimates fixture, written before any code for estimates: what Larkspur
 * Piano Service offers its customers in February and March 2028 and what comes
 * of it (a SYNTHETIC business; every name, number and figure is invented),
 * continuing the fixtures in LarkspurYear, LarkspurInvoicing, LarkspurExpenses,
 * LarkspurBank, LarkspurBills and LarkspurRecurring, which it reads and never
 * changes. Its expected figures (LarkspurEstimates/expected.json) are what
 * LarkspurEstimates/expectations.php works out from estimates.json and the six
 * earlier inputs, so a change to the data cannot leave them stale. The figures
 * worked out by hand (LarkspurEstimates/WORKED.md) guard the script itself: each
 * is written out here as a number, not read from the script. The shape of
 * estimates.json is checked here a second time with code of its own. No Books
 * class is used; estimates do not exist yet.
 */
class LarkspurEstimatesExpectationsTest extends TestCase
{
    private const ESTIMATE_EVENTS = ['estimate_draft', 'change_estimate_draft', 'issue_estimate', 'answer', 'copy_to_invoice', 'change_invoice_draft', 'discard_draft'];

    private static function read(string $file): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/'.$file)), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function input(): array
    {
        return self::read('LarkspurEstimates/estimates.json');
    }

    private static function expected(): array
    {
        return self::read('LarkspurEstimates/expected.json');
    }

    public function test_expected_json_is_what_the_script_works_out(): void
    {
        $computed = require base_path('tests/Support/LarkspurEstimates/expectations.php');
        $json = json_encode($computed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame((string) file_get_contents(base_path('tests/Support/LarkspurEstimates/expected.json')), $json);
    }

    public function test_the_scripts_own_checks_pass(): void
    {
        // The six earlier stories posted again equal their expected.json up to January 31, 2028, before and after the two
        // months are posted; every report is the same before and after each estimate event; what is invoiced so far is the
        // same worked two ways; each refused attempt breaks exactly the rule it names and changes nothing.
        $checks = self::expected()['checks'];

        $this->assertSame(2031, $checks['total']);
        $this->assertSame([], $checks['failed']);
    }

    public function test_the_input_is_well_formed(): void
    {
        $r = self::input();
        $recurring = self::read('LarkspurRecurring/expected.json');

        $this->assertStringStartsWith('SYNTHETIC.', $r['about']);
        $this->assertSame([$recurring['counts']['entries'], $recurring['counts']['last_new_entry']], [$r['continues']['entries_before'], $r['continues']['last_entry_number']]);
        foreach ($r['continues']['rows_before'] as $table => $rows) {
            $this->assertSame($recurring['last_ids'][$table], $rows, $table);
        }
        $this->assertSame('2028-02-01', $r['setup']['date']);
        $this->assertSame([[false, false], [false, false]], array_map(static fn (array $c): array => [$c['is_customer'], $c['is_vendor']], $r['setup']['new_contacts']));

        // Events: keys unique, in the order they are done; each names only what is made before it.
        $types = [...self::ESTIMATE_EVENTS, 'issue_invoice', 'make', 'post_draft', 'bill_payment', 'payment', 'transfer', 'tax_rate', 'void'];
        $done = ['setup' => $r['setup']['date']];
        $lines = [];
        $previous = $r['setup']['date'];
        foreach ($r['events'] as $e) {
            $this->assertArrayNotHasKey($e['key'], $done);
            $this->assertContains($e['type'], $types);
            $this->assertGreaterThanOrEqual($previous, $e['done_on'], $e['key']);
            $this->assertLessThanOrEqual($e['done_on'], $e['date'] ?? $e['done_on'], $e['key']);
            $this->assertNotSame('', $e['what']);
            foreach ([$e['draft_of'] ?? null, $e['estimate'] ?? null, $e['document'] ?? null, $e['replaces'] ?? null] as $named) {
                $this->assertTrue($named === null || isset($done[$named]), $e['key']);
            }
            if ($e['type'] === 'estimate_draft') {
                $lines[$e['key']] = count($e['lines']);
            }
            if ($e['type'] === 'issue_estimate') {
                $lines[$e['key']] = $lines[$e['draft_of']];
                $this->assertGreaterThan(0, $lines[$e['key']], $e['key']);
            }
            if ($e['type'] === 'answer') {
                $this->assertContains($e['answer'], ['accepted', 'declined', 'withdrawn'], $e['key']);
            }
            if ($e['type'] === 'copy_to_invoice') {
                $this->assertNotSame([], $e['lines'], $e['key']);
                $this->assertSame(array_values(array_unique($e['lines'])), $e['lines'], $e['key']);
                $this->assertLessThanOrEqual($lines[$e['estimate']], max($e['lines']), $e['key']);
            }
            if (in_array($e['type'], ['bill_payment', 'payment'], true)) {
                $this->assertSame($e['amount'], array_sum(array_column($e['applications'], 'amount')), $e['key']);
            }
            $previous = $done[$e['key']] = $e['done_on'];
        }
        $this->assertCount(53, $r['events']);
        foreach ($r['lock_changes'] as $c) {
            $this->assertGreaterThanOrEqual($done[$c['after_event']], $c['changed_on']);
            $done[$c['key']] = $c['changed_on'];
        }

        // The attempts: each names what it follows and, when refused, one reason that is explained; every reason is used.
        $used = [];
        foreach ($r['not_posted'] as $np) {
            $this->assertArrayHasKey($np['after'], $done, $np['key']);
            $this->assertGreaterThanOrEqual($done[$np['after']], $np['attempted_on'], $np['key']);
            $this->assertCount($np['outcome'] === 'refused' ? 1 : 0, $np['refused_because'], $np['key']);
            $this->assertArrayHasKey($np['action'] === 'repeat' ? 'of' : $np['action'], $np);
            $this->assertMatchesRegularExpression('/^[PQ], /', $np['rule'], $np['key']);
            array_push($used, ...$np['refused_because']);
        }
        $this->assertEqualsCanonicalizing(array_keys($r['conventions']['refusal_reasons']), array_values(array_unique($used)));

        // How the fixture reads what the plan left open is stated once in the conventions; WORKED.md and CONVENTIONS.md name each.
        $worked = (string) file_get_contents(base_path('tests/Support/LarkspurEstimates/WORKED.md'));
        $conventions = (string) file_get_contents(base_path('tests/Support/LarkspurEstimates/CONVENTIONS.md'));
        foreach (array_keys($r['conventions']) as $k) {
            if ($k !== 'about') {
                $this->assertStringContainsString('(`'.$k.'`)', $worked, $k);
                $this->assertStringContainsString('`'.$k.'`', $conventions, $k);
            }
        }
        $this->assertStringContainsString('**SYNTHETIC.**', $worked);
        $this->assertStringContainsString('**SYNTHETIC.**', $conventions);
        $this->assertStringContainsString('## Choices the plan left open', $worked);

        // No path from any machine in the fixture's files.
        foreach (['estimates.json', 'expectations.php', 'WORKED.md', 'CONVENTIONS.md', 'expected.json'] as $f) {
            $this->assertDoesNotMatchRegularExpression('/\b[A-Za-z]:[\\\\\/]|\/Users\/|\/home\//', (string) file_get_contents(base_path('tests/Support/LarkspurEstimates/'.$f)), $f);
        }
    }

    public function test_the_figures_of_section_q(): void
    {
        $e = self::expected();
        $by = array_column($e['estimates'], null, 'number');
        $invoices = array_column($e['invoices'], null, 'number');

        // Typed from the plan: 680.00 not taxable and 320.00 taxable at 8.25%, then 280.00.
        $this->assertSame([[68000, false], [32000, true]], array_map(static fn (array $l): array => [$l['amount'], $l['taxable']], $by['EST-0001']['lines']));
        $this->assertSame([82500, 2640, 102640], [$by['EST-0001']['rate_millionths'], $by['EST-0001']['tax'], $by['EST-0001']['total']]);
        $this->assertSame([28000, 2310, 98310], [$by['EST-0002']['lines'][1]['amount'], $by['EST-0002']['tax'], $by['EST-0002']['total']]);
        $this->assertSame(['EST-0001', 'accepted', 'By phone'], [$by['EST-0002']['replaces'], $by['EST-0002']['at_the_end']['reads'], $e['estimate_answers'][0]['note']]);
        $this->assertSame([['INV-1064'], ['INV-1062']], array_column($by['EST-0002']['at_the_end']['lines'], 'on'));
        $this->assertSame([30310, 68000, 98310], [$invoices['INV-1062']['total'], $invoices['INV-1064']['total'], $invoices['INV-1062']['total'] + $invoices['INV-1064']['total']]);
        $this->assertSame(['replaced by EST-0002', 'declined', 'out of date'], [$by['EST-0001']['at_the_end']['reads'], $by['EST-0003']['at_the_end']['reads'], $by['EST-0004']['at_the_end']['reads']]);
        $this->assertCount(18, $e['plan_figures']);
        $this->assertSame([], array_filter($e['plan_figures'], static fn (array $q): bool => ! $q['agrees']));
    }

    public function test_every_report_is_the_same_before_and_after_each_estimate_event(): void
    {
        $e = self::expected();
        $types = array_column(self::input()['events'], 'type', 'key');
        $around = $e['reports_around_each_event'];

        $this->assertSame(['trial_balance', 'balance_sheet', 'retained_earnings', 'income_statement', 'receivables', 'payables', 'receivables_by_age', 'what_you_owe', 'sales_tax', 'general_ledger'], $around['compared']);
        $this->assertSame(array_keys($types), array_column($around['events'], 'event'));

        $counts = ['estimate' => 0, 'posts nothing' => [], 'posts' => []];
        foreach ($around['events'] as $i => $q) {
            if (in_array($types[$q['event']], self::ESTIMATE_EVENTS, true)) {
                $counts['estimate']++;
                $this->assertTrue($q['of_an_estimate'], $q['event']);
                $this->assertSame([], $q['reports_changed'], $q['event']);
                $this->assertSame($q['before'], $q['after'], $q['event']);
                $this->assertSame([], $e['after_each_event']['events'][$i]['entries'], $q['event']);
            } else {
                $counts[$q['reports_changed'] === [] ? 'posts nothing' : 'posts'][] = $q['event'];
                $this->assertCount($q['reports_changed'] === [] ? 0 : 1, $e['after_each_event']['events'][$i]['entries'], $q['event']);
            }
        }
        $this->assertSame([30, 18], [$counts['estimate'], count($counts['posts'])]);
        $this->assertSame(['make-tuning-feb', 'rate-2028', 'make-insurance-feb', 'make-tuning-mar', 'make-insurance-mar'], $counts['posts nothing']);

        // The copy of the parts, and then their invoice: receivables, by age, and the quarter's sales tax.
        $by = array_column($around['events'], null, 'event');
        $some = static fn (array $figures): array => [$figures[6], $figures[7], $figures[9]];
        $this->assertSame([16500, 16500, 0], $some($by['copy-est-0002-parts']['after']));
        $this->assertSame([46810, 46810, 2310], $some($by['inv-parts']['after']));
        // Nothing in the ledger names an estimate.
        $this->assertStringNotContainsString('EST-', json_encode([$e['entries'], $e['ledgers']], JSON_THROW_ON_ERROR));
    }

    public function test_the_estimates_by_hand(): void
    {
        $e = self::expected();

        // Number, contact, date, good until, rate, before tax, taxable, exempt, tax, total.
        $this->assertSame([
            ['EST-0001', 'Pinecrest Senior Living', '2028-02-03', '2028-03-04', 82500, 100000, 32000, 0, 2640, 102640],
            ['EST-0002', 'Pinecrest Senior Living', '2028-02-07', '2028-03-08', 82500, 96000, 28000, 0, 2310, 98310],
            ['EST-0003', 'Oxbrindle Village Hall', '2028-02-09', '2028-03-10', 82500, 16500 + 26001 + 2400, 2400, 0, 198, 45099],
            ['EST-0004', 'Hollis Academy of Music', '2028-02-14', '2028-02-28', 82500, 37000, 0, 4000, 0, 37000],
            ['EST-0005', 'Fennimore Dance Studio', '2028-02-18', '2028-03-03', 82500, 17334 + 4500, 4500, 0, 371, 22205],
            ['EST-0006', 'Tamsin Okafor', '2028-02-28', '2028-03-29', 82500, 13001 + 6200, 6200, 0, 512, 19713],
            ['EST-0007', 'Ravi and Mei Lindqvist', '2028-03-20', '2028-04-19', 85000, 27000, 3000, 0, 255, 27255],
        ], array_map(static fn (array $q): array => [$q['number'], $q['contact'], $q['estimate_date'], $q['good_until'], $q['rate_millionths'], $q['subtotal'], $q['taxable'], $q['exempt'], $q['tax'], $q['total']], $e['estimates']));
        $this->assertSame(['EST-0006'], $e['rounding']['tax_at_exactly_half_a_cent']);
        $this->assertSame([255, [0, 128, 128]], [$e['rounding']['EST-0007_tax_on_one_invoice'], $e['rounding']['EST-0007_tax_if_each_line_had_its_own']]);
        $this->assertSame([[1, 3], [2, 2], [3, 2], [4, 2], [5, 2], [6, 2], [7, 2], [8, 1]], array_map(static fn (array $q): array => [$q['id'], $q['version']], $e['estimate_drafts']));
        $this->assertSame([null, []], [$e['estimate_drafts'][7]['estimate'], $e['estimate_drafts'][7]['lines']]);
        // The last one is dated in the closed month, and issued after the close.
        $this->assertSame(['2028-02-28', '2028-03-07'], [$e['estimates'][5]['estimate_date'], $e['estimates'][5]['issued_on']]);

        $this->assertSame([
            [1, 'EST-0002', 'accepted', '2028-02-10', '2028-02-10'], [2, 'EST-0003', 'declined', '2028-02-16', '2028-02-17'], [3, 'EST-0005', 'accepted', '2028-03-09', '2028-03-09'],
            [4, 'EST-0006', 'withdrawn', '2028-03-13', '2028-03-13'], [5, 'EST-0007', 'accepted', '2028-03-20', '2028-03-20'],
        ], array_map(static fn (array $a): array => [$a['id'], $a['estimate'], $a['answer'], $a['date'], $a['recorded_on']], $e['estimate_answers']));

        // Out of date from the day after the last one, and accepted all the same.
        $reads = static fn (string $day, string $number): string => $e['estimates_by_day'][$day][$number]['reads'];
        $this->assertSame(['open', 'out of date'], [$reads('2028-02-28', 'EST-0004'), $reads('2028-02-29', 'EST-0004')]);
        $this->assertSame(['open', 'out of date', 'accepted'], [$reads('2028-03-03', 'EST-0005'), $reads('2028-03-04', 'EST-0005'), $reads('2028-03-10', 'EST-0005')]);
        $this->assertSame(['open', 'replaced by EST-0002'], [$reads('2028-02-04', 'EST-0001'), $reads('2028-02-07', 'EST-0001')]);

        // The village hall never becomes a customer; the dance studio does with its first invoice.
        $this->assertSame([['Oxbrindle Village Hall', false, null, null], ['Fennimore Dance Studio', true, '2028-03-10', 'INV-1065']], array_map(array_values(...), $e['contacts']));
    }

    public function test_what_is_invoiced_so_far_by_hand(): void
    {
        $e = self::expected();

        // The estimate line, the invoice draft and the line's place in it.
        $this->assertSame([
            1 => ['EST-0002', 1, 20, 1], 2 => ['EST-0002', 2, 20, 2], 3 => ['EST-0002', 2, 21, 1], 4 => ['EST-0002', 1, 23, 1], 5 => ['EST-0002', 2, 24, 1],
            6 => ['EST-0005', 1, 25, 1], 7 => ['EST-0005', 2, 25, 2], 8 => ['EST-0007', 1, 27, 1], 9 => ['EST-0007', 2, 27, 2], 10 => ['EST-0007', 3, 27, 3],
        ], array_map(static fn (array $r): array => [$r['estimate'], $r['estimate_line_no'], $r['invoice_draft'], $r['draft_line_no']], array_column($e['estimate_invoicings'], null, 'id')));
        $this->assertSame([20 => 'discarded', 21 => 'issued', 22 => 'issued', 23 => 'issued', 24 => 'discarded', 25 => 'issued', 26 => 'issued', 27 => 'issued'], array_column($e['invoice_drafts'], 'ends_as', 'id'));

        // Invoiced so far, of it on drafts, and the rest, before tax.
        $after = array_column($e['after_each_event']['events'], 'estimates', 'event');
        $this->assertSame([
            'copy-est-0002-whole' => [96000, 96000, 0], 'discard-est-0002-whole' => [0, 0, 96000], 'copy-est-0002-parts' => [28000, 28000, 68000], 'inv-parts' => [28000, 0, 68000],
            'copy-est-0002-labor' => [96000, 68000, 0], 'inv-labor' => [96000, 0, 0], 'copy-est-0002-parts-again' => [96000, 0, 0], 'discard-est-0002-parts-again' => [96000, 0, 0],
        ], array_map(static fn (array $of): array => array_slice($of['EST-0002'], 1), array_intersect_key($after, array_flip(['copy-est-0002-whole', 'discard-est-0002-whole', 'copy-est-0002-parts', 'inv-parts', 'copy-est-0002-labor', 'inv-labor', 'copy-est-0002-parts-again', 'discard-est-0002-parts-again']))));
        $this->assertSame([[27000, 0, 0], [0, 0, 27000]], [array_slice($after['inv-lindqvist']['EST-0007'], 1), array_slice($after['void-inv-lindqvist']['EST-0007'], 1)]);
        // The quantity typed over on the invoice draft: the estimate's own amount counts, and the invoice has its own.
        $this->assertSame([21834, 0, 17501], [$e['estimates'][4]['at_the_end']['invoiced_so_far'], $e['estimates'][4]['at_the_end']['rest'], $e['estimates'][4]['invoiced_in_fact_before_tax']]);
    }

    public function test_the_pdfs_by_hand(): void
    {
        $pdfs = self::expected()['pdfs'];

        $this->assertSame([
            'title' => 'Estimate EST-0001', 'heading' => 'Estimate', 'number' => 'EST-0001',
            'from' => ['name' => 'Larkspur Piano Service', 'address' => "14 Larkspur Lane\nBrindlewick"],
            'to' => ['name' => 'Pinecrest Senior Living', 'address' => "1 Pinecrest Drive\nOxbrindle", 'email' => 'office@pinecrest-living.test'],
            'date' => 'February 3, 2028', 'good_until' => 'March 4, 2028', 'introduction' => 'Work on the two pianos in the day room.',
            'lines' => [
                ['description' => 'Action regulation, per piano', 'taxable' => false, 'quantity' => '2', 'unit_price' => '340.00', 'amount' => '680.00'],
                ['description' => 'Hammers and dampers, per piano', 'taxable' => true, 'quantity' => '2', 'unit_price' => '160.00', 'amount' => '320.00'],
            ],
            'subtotal' => '1,000.00', 'tax' => ['label' => 'Sales tax 8.25% on $320.00', 'amount' => '26.40'],
            'tax_sentence' => "An invoice for this work uses the sales tax rate on the invoice's own date.",
            'total' => '$1,026.40', 'exempt_note' => null,
            'notes' => 'The work takes about two weeks from the day the parts arrive.', 'terms' => 'Parts are invoiced when they are ordered, labor when the work is done.',
            'does_not_say' => ['Amount due', 'Due date'],
        ], $pdfs['EST-0001']);
        $this->assertSame([['label' => 'Sales tax: exempt', 'amount' => '0.00'], null, 'Exemption certificate on file, January 2027'], [$pdfs['EST-0004']['tax'], $pdfs['EST-0004']['tax_sentence'], $pdfs['EST-0004']['exempt_note']]);
        $this->assertSame(['1.5', 'Sales tax 8.25% on $62.00', '5.12'], [$pdfs['EST-0006']['lines'][0]['quantity'], $pdfs['EST-0006']['tax']['label'], $pdfs['EST-0006']['tax']['amount']]);
        $this->assertSame('Sales tax 8.5% on $30.00', $pdfs['EST-0007']['tax']['label']);
    }

    public function test_the_entries_by_hand(): void
    {
        $e = self::expected();

        $this->assertSame([241, 18, 259, 'J-0241', 'J-0258'], [$e['counts']['entries_before'], $e['counts']['entries_posted'], $e['counts']['entries'], $e['counts']['first_new_entry'], $e['counts']['last_new_entry']]);
        $this->assertSame(['bill_payment' => 3, 'customer_payment' => 3, 'invoice' => 6, 'journal' => 2, 'reversal' => 1, 'transfer' => 1, 'vendor_bill' => 2], $e['counts']['by_kind']);
        $this->assertSame([
            'J-0241' => ['2028-02-01', ['1020', -100000], ['1010', 100000]],
            'J-0242' => ['2028-02-01', ['2100', -85000], ['6010', 85000]],
            'J-0243' => ['2028-02-01', ['1010', -85000], ['2100', 85000]],
            'J-0244' => ['2028-02-08', ['1010', -15000], ['2100', 15000]],
            'J-0245' => ['2028-02-11', ['1200', 30310], ['4030', -28000], ['2200', -2310]],
            'J-0246' => ['2028-02-15', ['1200', 16500], ['4010', -16500]],
            'J-0247' => ['2028-02-21', ['1010', 46810], ['1200', -46810]],
            'J-0248' => ['2028-02-25', ['1200', 68000], ['4020', -68000]],
            'J-0249' => ['2028-02-29', ['6020', 5350], ['1300', -5350]],
            'J-0250' => ['2028-03-01', ['2100', -85000], ['6010', 85000]],
            'J-0251' => ['2028-03-01', ['1010', -85000], ['2100', 85000]],
            'J-0252' => ['2028-03-10', ['1200', 17884], ['4020', -13001], ['4030', -4500], ['2200', -383]],
            'J-0253' => ['2028-03-15', ['1200', 16500], ['4010', -16500]],
            'J-0254' => ['2028-03-17', ['1010', 84500], ['1200', -84500]],
            'J-0255' => ['2028-03-20', ['1200', 27255], ['4020', -24000], ['4030', -3000], ['2200', -255]],
            'J-0256' => ['2028-03-22', ['1200', -27255], ['4020', 24000], ['4030', 3000], ['2200', 255]],
            'J-0257' => ['2028-03-24', ['1010', 17884], ['1200', -17884]],
            'J-0258' => ['2028-03-31', ['6020', 5350], ['1300', -5350]],
        ], array_map(static fn (array $q): array => [$q['date'], ...array_map(static fn (array $l): array => [$l['account'], $l['debit'] - $l['credit']], $q['lines'])], array_column($e['entries'], null, 'number')));
        $this->assertSame([
            ['INV-1062', 21, '2028-02-11', '2028-03-12', 30310, 0], ['INV-1063', 22, '2028-02-15', '2028-03-16', 16500, 0], ['INV-1064', 23, '2028-02-25', '2028-03-26', 68000, 0],
            ['INV-1065', 25, '2028-03-10', '2028-04-09', 17884, 0], ['INV-1066', 26, '2028-03-15', '2028-04-14', 16500, 16500], ['INV-1067', 27, '2028-03-20', '2028-04-19', 27255, 0],
        ], array_map(static fn (array $q): array => [$q['number'], $q['draft'], $q['issue_date'], $q['due_date'], $q['total'], $q['open_at_the_end']], $e['invoices']));
    }

    public function test_the_balances_and_reports_by_hand(): void
    {
        $e = self::expected();
        $day = $e['balances_by_day']['days'];

        // Checking, savings, the card as owed, receivables, prepaid insurance, payables, sales tax owed.
        $this->assertSame([82651, 283628, 40420, 16500, 53500, 15000, 0], $day['2028-01-31']);
        $this->assertSame([82651 + 100000 - 85000 - 15000 + 46810, 183628, 40420, 84500, 48150, 0, 2310], $day['2028-02-29']);
        $this->assertSame([129461 - 85000 + 84500 + 17884, 183628, 40420, 16500, 42800, 0, 2310 + 383], $day['2028-03-31']);

        $is = $e['income_statements'];
        $this->assertSame([16500 + 68000 + 28000 - 85000 - 5350, 16500 + 13001 + 4500 - 85000 - 5350, -73850 + 22150 - 56349], [$is['2028-02']['net_income'], $is['2028-03']['net_income'], $is['2028-Q1']['net_income']]);
        $sheet = static fn (string $d): array => [$e['balance_sheets'][$d]['total_assets'], $e['balance_sheets'][$d]['total_liabilities'], $e['balance_sheets'][$d]['total_equity']];
        $this->assertSame([[1452679, 386758, 1065921], [1462139, 374068, 1088071], [1406173, 374451, 1031722]], array_map($sheet, ['2028-01-31', '2028-02-29', '2028-03-31']));

        // Sales tax: February at the old rate, March at the new one less the void.
        $tax = $e['sales_tax'];
        $this->assertSame([[82500], [85000], [82500, 85000]], array_map(static fn (string $p): array => array_column($tax[$p]['by_rate'], 'rate_millionths'), ['2028-02', '2028-03', '2028-Q1']));
        $this->assertSame(['taxable' => 28000, 'exempt' => 0, 'non_taxable' => 84500, 'tax' => 2310], $tax['2028-02']['net']);
        $this->assertSame([['taxable' => 7500, 'exempt' => 0, 'non_taxable' => 53501, 'tax' => 638], ['taxable' => 3000, 'exempt' => 0, 'non_taxable' => 24000, 'tax' => 255]], [$tax['2028-03']['by_rate'][0]['invoices'], $tax['2028-03']['by_rate'][0]['voids']]);
        $this->assertSame([2693, 2693], [$tax['2028-Q1']['net']['tax'], $tax['2028-Q1']['account_moved']]);

        // The close and the year's checklist take no notice of an estimate; the draws are still due.
        $this->assertSame([0, ['estimates_with_no_answer' => 1, 'estimate_drafts_open' => 1]], [$e['year_2028_checklist_on_march_31']['checklist']['drafts_dated_in_year'], $e['year_2028_checklist_on_march_31']['not_counted']]);
        $this->assertSame([["Owner's draw", '2028-02-11', '2028-03-01'], ["Owner's draw", '2028-02-25', '2028-03-01'], ["Owner's draw", '2028-03-10', '2028-03-10'], ["Owner's draw", '2028-03-24', '2028-03-24']], array_map(static fn (array $l): array => [$l['schedule'], $l['due_date'], $l['offered_date']], $e['due_lists']['2028-03-31']));
    }

    public function test_the_attempts_that_must_be_refused_or_answered_with_the_first_result(): void
    {
        $e = self::expected();
        $np = array_column($e['not_posted'], null, 'key');

        $this->assertEquals([20, ['refused' => 16, 'returns_existing' => 4]], [$e['counts']['not_posted'], $e['counts']['not_posted_by_outcome']]);
        $this->assertSame([
            'draft-saved-from-an-old-page' => 'draft_changed_elsewhere',
            'est-0001-changed' => 'draft_issued',
            'est-0001-answered-before-its-date' => 'answer_before_estimate',
            'est-0001-accepted-once-replaced' => 'estimate_replaced',
            'est-0001-invoiced-once-replaced' => 'estimate_replaced',
            'est-0001-replaced-twice' => 'estimate_replaced',
            'parts-taken-while-in-a-draft' => 'line_taken',
            'parts-taken-once-invoiced' => 'line_taken',
            'whole-taken-once-the-parts-are' => 'line_taken',
            'no-line-chosen' => 'no_lines_chosen',
            'est-0002-replaced-once-invoiced' => 'estimate_has_invoiced_lines',
            'good-until-before-its-date' => 'good_until_before_date',
            'est-0003-invoiced-once-declined' => 'estimate_declined_or_withdrawn',
            'fennimore-invoice-dated-in-february' => 'date_in_closed_books',
            'est-0006-invoiced-once-withdrawn' => 'estimate_declined_or_withdrawn',
            'westbrook-issued-with-no-lines' => 'no_lines',
        ], array_map(static fn (array $q): string => implode(',', $q['refused_because']), array_filter($np, static fn (array $q): bool => $q['outcome'] === 'refused')));
        foreach ($np as $q) {
            $this->assertSame($q['refused_because'], $q['applying_it_would_break'], $q['key']);
            $this->assertTrue($q['wrote_nothing'], $q['key']);
        }
        $this->assertSame([
            'draft-form-twice' => 'estimate draft 1',
            'est-0001-issued-twice' => 'EST-0001',
            'accept-form-twice' => 'answer 1 to EST-0002',
            'copy-form-twice' => 'invoice draft 21 and invoicing 3',
        ], array_map(static fn (array $q): string => $q['returns'], array_filter($np, static fn (array $q): bool => $q['outcome'] === 'returns_existing')));
    }

    public function test_nothing_earlier_changed(): void
    {
        $e = self::expected();
        $recurring = self::read('LarkspurRecurring/expected.json');

        foreach (['trial_balances', 'balance_sheets', 'receivables', 'payables', 'retained_earnings'] as $report) {
            $this->assertSame($recurring[$report]['2028-01-31'], $e[$report]['2028-01-31'], $report);
        }
        $this->assertTrue($e['earlier_figures']['unchanged']);
        $this->assertSame(['year', 'invoicing', 'expenses', 'bank', 'bills', 'recurring'], array_keys($e['counts']['earlier_figures_compared']));
        $this->assertGreaterThan(2900, min($e['counts']['earlier_figures_compared']));
    }
}
