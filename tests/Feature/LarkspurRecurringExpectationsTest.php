<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The recurring documents fixture, written before any code for schedules or
 * reversing entries: what comes round every month at Larkspur Piano Service,
 * December 2027 and January 2028, and the close of 2027 (a SYNTHETIC business;
 * every name, number and figure is invented), continuing the fixtures in
 * LarkspurYear, LarkspurInvoicing, LarkspurExpenses, LarkspurBank and
 * LarkspurBills, which it reads and never changes. Its expected figures
 * (LarkspurRecurring/expected.json) are what LarkspurRecurring/expectations.php
 * works out from recurring.json and the five earlier inputs, so a change to
 * the data cannot leave them stale. The figures worked out by hand
 * (LarkspurRecurring/WORKED.md) guard the script itself: each is written out
 * here as a number, not read from the script. The shape of recurring.json is
 * checked here a second time with code of its own. No Books class is used;
 * schedules do not exist yet.
 */
class LarkspurRecurringExpectationsTest extends TestCase
{
    private static function read(string $file): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/'.$file)), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function input(): array
    {
        return self::read('LarkspurRecurring/recurring.json');
    }

    private static function expected(): array
    {
        return self::read('LarkspurRecurring/expected.json');
    }

    public function test_expected_json_is_what_the_script_works_out(): void
    {
        $computed = require base_path('tests/Support/LarkspurRecurring/expectations.php');
        $json = json_encode($computed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame((string) file_get_contents(base_path('tests/Support/LarkspurRecurring/expected.json')), $json);
    }

    public function test_the_scripts_own_checks_pass(): void
    {
        // The five earlier stories posted again equal their expected.json up to November 30, 2027, before and after the two
        // months are posted; every entry and the ledger sum to zero; each due date has one answer that stands; the schedules'
        // dates are the same worked two ways; each refused attempt breaks exactly the rule it names and changes nothing.
        $checks = self::expected()['checks'];

        $this->assertSame(1816, $checks['total']);
        $this->assertSame([], $checks['failed']);
    }

    public function test_the_input_is_well_formed(): void
    {
        $r = self::input();
        $bills = self::read('LarkspurBills/expected.json');

        $this->assertStringStartsWith('SYNTHETIC.', $r['about']);
        $this->assertSame([$bills['counts']['entries'], $bills['counts']['last_new_entry']], [$r['continues']['entries_before'], $r['continues']['last_entry_number']]);
        foreach ($r['continues']['rows_before'] as $table => $rows) {
            $this->assertSame($bills['last_ids'][$table], $rows, $table);
        }
        $this->assertSame('2027-12-01', $r['setup']['date']);

        // Events: keys unique, in the order they are done; amounts whole cents above zero, a document's parts adding up to it.
        $types = ['schedule', 'make', 'link', 'skip', 'change_schedule', 'retire_schedule', 'retire_account', 'discard_draft', 'issue_invoice', 'post_draft', 'reversing_entry', 'bill', 'bill_payment', 'payment', 'expense', 'transfer', 'typed_lines', 'void'];
        $done = ['setup' => $r['setup']['date']];
        $kinds = [];
        $answered = [];
        $previous = $r['setup']['date'];
        foreach ($r['events'] as $e) {
            $this->assertArrayNotHasKey($e['key'], $done);
            $this->assertContains($e['type'], $types);
            $this->assertGreaterThanOrEqual($previous, $e['done_on'], $e['key']);
            $this->assertLessThanOrEqual($e['done_on'], $e['date'] ?? $e['done_on'], $e['key']);
            $this->assertNotSame('', $e['what']);
            if ($e['type'] === 'schedule') {
                $kinds[$e['key']] = $e['kind'];
                $this->assertContains($e['unit'], ['week', 'month'], $e['key']);
                $this->assertGreaterThan(0, $e['every'], $e['key']);
                if ($e['kind'] === 'journal') {
                    $this->assertSame(0, array_sum(array_column($e['fill']['lines'], 'amount')), $e['key']);
                }
                if (in_array($e['kind'], ['bill', 'expense'], true)) {
                    $this->assertSame($e['fill']['amount'], count($e['fill']['lines']) === 1 ? $e['fill']['lines'][0]['amount'] : null, $e['key']);
                }
            }
            if (in_array($e['type'], ['make', 'link', 'skip'], true)) {
                // An answer names a schedule made before it, a date already come, and the next attempt for that date.
                $this->assertArrayHasKey($e['schedule'], $kinds, $e['key']);
                $this->assertLessThanOrEqual($e['done_on'], $e['due_date'], $e['key']);
                $date = $e['schedule'].'|'.$e['due_date'];
                $this->assertSame(($answered[$date] ?? 0) + 1, $e['attempt'], $e['key']);
                $answered[$date] = $e['attempt'];
                $this->assertSame($e['type'] === 'make' && in_array($kinds[$e['schedule']], ['invoice', 'journal'], true), isset($e['draft']), $e['key']);
            }
            if (in_array($e['type'], ['bill', 'expense'], true)) {
                $this->assertGreaterThan(0, $e['amount'], $e['key']);
                $this->assertSame($e['amount'], array_sum(array_column($e['lines'], 'amount')), $e['key']);
            }
            if (in_array($e['type'], ['bill_payment', 'payment'], true)) {
                $this->assertSame($e['amount'], array_sum(array_column($e['applications'], 'amount')), $e['key']);
            }
            if ($e['type'] === 'reversing_entry') {
                $this->assertSame(0, array_sum(array_column($e['lines'], 'amount')), $e['key']);
                $this->assertGreaterThan($e['date'], $e['reverse_on'], $e['key']);
            }
            foreach ([$e['document'] ?? null, $e['draft_of'] ?? null, in_array($e['type'], ['change_schedule', 'retire_schedule'], true) ? $e['schedule'] : null] as $named) {
                $this->assertTrue($named === null || isset($done[$named]), $e['key']);
            }
            $previous = $done[$e['key']] = $e['done_on'];
        }
        $this->assertCount(37, $r['events']);
        $this->assertCount(5, $kinds);
        $this->assertEqualsCanonicalizing(['bill', 'expense', 'journal', 'invoice'], array_values(array_unique($kinds)));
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
            $this->assertMatchesRegularExpression('/^[LMN], /', $np['rule'], $np['key']);
            array_push($used, ...$np['refused_because']);
        }
        $this->assertEqualsCanonicalizing(array_keys($r['conventions']['refusal_reasons']), array_values(array_unique($used)));

        // How the fixture reads what the plan left open is stated once in the conventions; WORKED.md and CONVENTIONS.md name each.
        $worked = (string) file_get_contents(base_path('tests/Support/LarkspurRecurring/WORKED.md'));
        $conventions = (string) file_get_contents(base_path('tests/Support/LarkspurRecurring/CONVENTIONS.md'));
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
        foreach (['recurring.json', 'expectations.php', 'WORKED.md', 'CONVENTIONS.md', 'expected.json'] as $f) {
            $this->assertDoesNotMatchRegularExpression('/\b[A-Za-z]:[\\\\\/]|\/Users\/|\/home\//', (string) file_get_contents(base_path('tests/Support/LarkspurRecurring/'.$f)), $f);
        }
    }

    public function test_the_entries_by_hand(): void
    {
        $e = self::expected();
        $by = array_column($e['entries'], null, 'number');

        $this->assertSame([221, 20, 241, 'J-0221', 'J-0240'], [$e['counts']['entries_before'], $e['counts']['entries_posted'], $e['counts']['entries'], $e['counts']['first_new_entry'], $e['counts']['last_new_entry']]);
        $this->assertSame(['bill_payment' => 3, 'customer_payment' => 1, 'expense' => 4, 'invoice' => 2, 'journal' => 3, 'reversal' => 2, 'transfer' => 1, 'vendor_bill' => 4], $e['counts']['by_kind']);

        // Every entry: its date, the day it was recorded, and its lines in order, a debit above zero.
        $this->assertSame([
            'J-0221' => ['2027-12-01', '2027-12-01', ['2100', -85000], ['6010', 85000]],
            'J-0222' => ['2027-12-01', '2027-12-01', ['1010', -85000], ['2100', 85000]],
            'J-0223' => ['2027-12-15', '2027-12-17', ['1200', 16500], ['4010', -16500]],
            'J-0224' => ['2027-12-22', '2027-12-22', ['1010', -64200], ['2100', 64200]],
            'J-0225' => ['2027-12-28', '2027-12-29', ['2010', -12000], ['6120', 12000]],
            'J-0226' => ['2027-12-31', '2027-12-31', ['6100', 15000], ['2300', -15000]],
            'J-0227' => ['2028-01-01', '2027-12-31', ['6100', -15000], ['2300', 15000]],
            'J-0228' => ['2027-12-17', '2028-01-03', ['1020', -15000], ['3020', 15000]],
            'J-0229' => ['2028-01-01', '2028-01-03', ['2100', -95000], ['6010', 95000]],
            'J-0230' => ['2028-01-04', '2028-01-04', ['2100', 95000], ['6010', -95000]],
            'J-0231' => ['2028-01-01', '2028-01-04', ['2100', -85000], ['6010', 85000]],
            'J-0232' => ['2028-01-04', '2028-01-04', ['1020', -120000], ['1010', 120000]],
            'J-0233' => ['2028-01-04', '2028-01-04', ['1010', -85000], ['2100', 85000]],
            'J-0234' => ['2028-01-08', '2028-01-08', ['2100', -15000], ['6100', 15000]],
            'J-0235' => ['2027-12-31', '2028-01-10', ['6020', 5350], ['1300', -5350]],
            'J-0236' => ['2028-01-01', '2028-01-14', ['1020', -20000], ['3020', 20000]],
            'J-0237' => ['2028-01-14', '2028-01-14', ['1020', -20000], ['3020', 20000]],
            'J-0238' => ['2028-01-15', '2028-01-17', ['1200', 16500], ['4010', -16500]],
            'J-0239' => ['2028-01-20', '2028-01-20', ['1010', 33000], ['1200', -33000]],
            'J-0240' => ['2028-01-31', '2028-01-31', ['6020', 5350], ['1300', -5350]],
        ], array_map(static fn (array $q): array => [$q['date'], $q['posted_on'], ...array_map(static fn (array $l): array => [$l['account'], $l['debit'] - $l['credit']], $q['lines'])], $by));

        // Nothing new posts: each entry's source is the document's own.
        $this->assertSame([
            ['type' => 'vendor_bill', 'id' => 10, 'event' => 'recorded'], ['type' => 'invoice', 'id' => 21, 'event' => 'issued'], ['type' => 'expense', 'id' => 34, 'event' => 'paid'],
            ['type' => 'journal_draft', 'id' => 113, 'event' => 'posted'], ['type' => 'ledger_entry', 'id' => 227, 'event' => 'reversed'], ['type' => 'journal_draft', 'id' => 112, 'event' => 'posted'],
        ], array_map(static fn (string $n): array => $by[$n]['source'], ['J-0221', 'J-0223', 'J-0225', 'J-0226', 'J-0227', 'J-0235']));
        // The accrual and its reversal name each other, and the void its bill.
        $this->assertSame(['J-0227', 'J-0226', 'Reverses J-0226', 'J-0229'], [$by['J-0226']['reversed_by'], $by['J-0227']['reverses'], $by['J-0227']['memo'], $by['J-0230']['reverses']]);
        $this->assertSame(['Bill 10, Cedar Lane Properties', 'Expense 34, Pellbrook Hosting, card', 'Insurance used', 'Void of Bill 11: The rent was not raised.'], array_map(static fn (string $n): string => $by[$n]['memo'], ['J-0221', 'J-0225', 'J-0235', 'J-0230']));
    }

    public function test_the_schedules_and_their_dates_by_hand(): void
    {
        $e = self::expected();
        $dates = array_column($e['schedules'], 'dates', 'name');

        $this->assertSame([1 => 'Rent', 2 => 'Hosting', 3 => 'Insurance used', 4 => 'Monthly tuning', 5 => "Owner's draw"], array_column($e['schedules'], 'name', 'id'));
        $this->assertSame(['2027-12-31', '2028-01-31', '2028-02-29', '2028-03-31', '2028-04-30', '2028-05-31', '2028-06-30', '2028-07-31', '2028-08-31', '2028-09-30', '2028-10-31', '2028-11-30'], $dates['Insurance used']);
        $this->assertSame(['2027-12-29', '2028-01-29', '2028-02-29', '2028-03-29'], $dates['Hosting']);
        $this->assertSame(['2027-12-17', '2027-12-31', '2028-01-14', '2028-01-28', '2028-02-11', '2028-02-25', '2028-03-10', '2028-03-24'], $dates["Owner's draw"]);
        $this->assertSame([58850, 53500, 48150, 42800, 37450, 32100, 26750, 21400, 16050, 10700, 5350, 0], array_column($e['insurance_dates'], 'prepaid_after'));
        $this->assertSame(64200, 12 * 5350);
        $this->assertSame([[1, null], [2, '2028-01-31'], [1, null], [1, null], [2, null]], array_map(static fn (array $s): array => [$s['version'], $s['retired_on']], $e['schedules']));

        // Every answer: the schedule, the date, the attempt, the answer, what it names, the day, and whether it stands.
        $this->assertSame([
            1 => ['Rent', '2027-12-01', 1, 'made', 'Bill 10', '2027-12-01', true],
            2 => ['Monthly tuning', '2027-12-15', 1, 'made', 'invoice draft 17', '2027-12-15', false],
            3 => ['Monthly tuning', '2027-12-15', 2, 'made', 'invoice draft 18', '2027-12-17', true],
            4 => ['Hosting', '2027-12-29', 1, 'linked', 'Expense 34', '2027-12-29', true],
            5 => ['Insurance used', '2027-12-31', 1, 'made', 'journal draft 112', '2027-12-31', true],
            6 => ["Owner's draw", '2027-12-17', 1, 'made', 'Expense 35', '2028-01-03', true],
            7 => ['Rent', '2028-01-01', 1, 'made', 'Bill 11', '2028-01-03', false],
            8 => ['Rent', '2028-01-01', 2, 'made', 'Bill 12', '2028-01-04', true],
            9 => ["Owner's draw", '2027-12-31', 1, 'made', 'Expense 36', '2028-01-14', true],
            10 => ["Owner's draw", '2028-01-14', 1, 'made', 'Expense 37', '2028-01-14', true],
            11 => ['Monthly tuning', '2028-01-15', 1, 'made', 'invoice draft 19', '2028-01-17', true],
            12 => ["Owner's draw", '2028-01-28', 1, 'skipped', null, '2028-01-31', true],
            13 => ['Hosting', '2028-01-29', 1, 'skipped', null, '2028-01-31', true],
            14 => ['Insurance used', '2028-01-31', 1, 'made', 'journal draft 114', '2028-01-31', true],
        ], array_map(static fn (array $o): array => [$o['schedule'], $o['due_date'], $o['attempt'], $o['answer'], $o['document'], $o['recorded_on'], $o['stands_at_the_end']], array_column($e['schedule_occurrences'], null, 'id')));
        $answers = array_column($e['schedule_occurrences'], null, 'id');
        $this->assertSame([null, 'The website was given up in December.'], [$answers[12]['reason'], $answers[13]['reason']]);
        // The hosting line points at the bank's expense before it is linked; the draw of December 31 is offered on January 1.
        $this->assertSame([['Expense 34'], ['6120 Website and software'], '2028-01-01'], [$answers[4]['due_line']['may_be'], $answers[13]['due_line']['to_repair'], $answers[9]['due_line']['offered_date']]);
        $this->assertSame([null, 20000, 20000], [$answers[6]['due_line']['amount'], $answers[9]['due_line']['amount'], $answers[10]['due_line']['amount']]);
    }

    public function test_the_due_list_by_hand(): void
    {
        $short = static fn (array $list): array => array_map(static fn (array $l): string => $l['schedule'].' '.substr($l['due_date'], 5), $list);
        $lists = array_map(static fn (array $d): array => [$short($d['on_opening']), $short($d['at_the_end'])], self::expected()['due_lists']);

        $this->assertSame([
            '2027-12-01' => [[], []],
            '2027-12-15' => [['Monthly tuning 12-15'], ['Monthly tuning 12-15']],
            '2027-12-17' => [['Monthly tuning 12-15', "Owner's draw 12-17"], ["Owner's draw 12-17"]],
            '2027-12-22' => [["Owner's draw 12-17"], ["Owner's draw 12-17"]],
            '2027-12-29' => [["Owner's draw 12-17", 'Hosting 12-29'], ["Owner's draw 12-17"]],
            '2027-12-31' => [["Owner's draw 12-17", 'Insurance used 12-31', "Owner's draw 12-31"], ["Owner's draw 12-17", "Owner's draw 12-31"]],
            '2028-01-03' => [["Owner's draw 12-17", "Owner's draw 12-31", 'Rent 01-01'], ["Owner's draw 12-31"]],
            '2028-01-04' => [["Owner's draw 12-31"], ["Owner's draw 12-31"]],
            '2028-01-08' => [["Owner's draw 12-31"], ["Owner's draw 12-31"]],
            '2028-01-10' => [["Owner's draw 12-31"], ["Owner's draw 12-31"]],
            '2028-01-14' => [["Owner's draw 12-31", "Owner's draw 01-14"], []],
            '2028-01-17' => [['Monthly tuning 01-15'], []],
            '2028-01-20' => [[], []],
            '2028-01-31' => [["Owner's draw 01-28", 'Hosting 01-29', 'Insurance used 01-31'], []],
        ], $lists);
        // The close of January 10 moves the date offered, not the date due.
        $tenth = self::expected()['due_lists']['2028-01-10'];
        $this->assertSame(['2027-12-31', '2028-01-01'], [$tenth['on_opening'][0]['offered_date'], $tenth['at_the_end'][0]['offered_date']]);
    }

    public function test_the_documents_by_hand(): void
    {
        $e = self::expected();

        $this->assertSame([
            'Bill 10' => ['WR-2027-12', '2027-12-01', '2027-12-01', 85000, 'J-0221', 0],
            'Bill 11' => ['WR-2028-01', '2028-01-01', '2028-01-01', 95000, 'J-0229', 0],
            'Bill 12' => ['WR-2028-01', '2028-01-01', '2028-01-01', 85000, 'J-0231', 0],
            'Bill 13' => ['2028-006', '2028-01-08', '2028-01-08', 15000, 'J-0234', 15000],
        ], array_map(static fn (array $q): array => [$q['number'], $q['bill_date'], $q['due_date'], $q['total'], $q['entry'], $q['owed_at_the_end']], array_column($e['vendor_bills'], null, 'label')));
        $this->assertSame(['id' => 10, 'date' => '2028-01-04', 'entry' => 'J-0230'], $e['vendor_bills'][1]['void']);
        $this->assertSame([['Bill payment 9', '1212', 85000], ['Bill payment 10', '1213', 64200], ['Bill payment 11', '1214', 85000]], array_map(static fn (array $q): array => [$q['label'], $q['reference'], $q['amount']], $e['bill_payments']));
        $this->assertSame([[13, 'Bill 10'], [14, 'Bill 9'], [15, 'Bill 12']], array_map(static fn (array $a): array => [$a['id'], $a['bill']], $e['bill_applications']));
        $this->assertSame(['1212', '1213', '1214'], array_values(array_column($e['check_numbers'], 'suggested')));
        $this->assertSame([
            ['Expense 34', '2027-12-28', 'Pellbrook Hosting', '2010', 12000], ['Expense 35', '2027-12-17', null, '1020', 15000], ['Expense 36', '2028-01-01', null, '1020', 20000], ['Expense 37', '2028-01-14', null, '1020', 20000],
        ], array_map(static fn (array $q): array => [$q['label'], $q['date'], $q['vendor'], $q['account'], $q['amount']], $e['expenses']));
        $this->assertSame([['INV-1060', 18, '2027-12-15', '2028-01-14', 16500, 0], ['INV-1061', 19, '2028-01-15', '2028-02-14', 16500, 16500]], array_map(static fn (array $q): array => [$q['number'], $q['draft'], $q['issue_date'], $q['due_date'], $q['total'], $q['open_at_the_end']], $e['invoices']));
        $this->assertSame([17 => 'discarded', 18 => 'issued', 19 => 'issued'], array_column($e['invoice_drafts'], 'ends_as', 'id'));
        $this->assertSame([112 => 'J-0235', 113 => 'J-0226', 114 => 'J-0240'], array_column($e['journal_drafts'], 'entry', 'id'));

        // The keys, worked here again: the schedule, the due date and the attempt; and the bank line's.
        $key = static fn (string $text): string => substr(hash('sha256', $text), 0, 32);
        $this->assertSame([$key('schedule|1|2027-12-01|1'), $key('schedule|1|2028-01-01|1'), $key('schedule|1|2028-01-01|2'), 'bill-ashgrove-dec'], array_column($e['vendor_bills'], 'request_key'));
        $this->assertSame([$key('schedule|4|2027-12-15|1'), $key('schedule|4|2027-12-15|2'), $key('schedule|4|2028-01-15|1')], array_column($e['invoice_drafts'], 'form_key'));
        $this->assertSame([$key('bank-line|23|expense|0'), $key('schedule|5|2027-12-17|1'), $key('schedule|5|2027-12-31|1'), $key('schedule|5|2028-01-14|1')], array_column($e['expenses'], 'request_key'));
        $this->assertSame([23, -12000, 22, ['J-0225 line 1']], [$e['bank']['bank_lines'][0]['id'], $e['bank']['bank_lines'][0]['amount'], $e['bank']['matches'][0]['id'], $e['bank']['matches'][0]['money_lines']]);
    }

    public function test_the_balances_and_reports_by_hand(): void
    {
        $e = self::expected();
        $day = $e['balances_by_day']['days'];

        // Checking, savings, the card as owed, receivables, prepaid insurance, payables, accrued.
        $this->assertSame([163851, 458628, 28420, 16500, 64200, 64200, 0], $day['2027-11-30']);
        $this->assertSame([163851 - 85000 - 64200, 458628 - 15000, 28420 + 12000, 16500 + 16500, 64200 - 5350, 0, 15000], $day['2027-12-31']);
        $this->assertSame([14651 + 120000 - 85000 + 33000, 443628 - 20000 - 120000 - 20000, 40420, 33000 + 16500 - 33000, 58850 - 5350, 15000, 0], $day['2028-01-31']);
        $this->assertSame([14651, 82651, 53500], [$day['2027-12-31'][0], $day['2028-01-31'][0], $day['2028-01-31'][4]]);

        $is = $e['income_statements'];
        $costs = static fn (string $m): array => array_column($is[$m]['expenses'], 'amount', 'code');
        $this->assertSame(['6010' => 85000, '6020' => 5350, '6100' => 15000, '6120' => 12000], $costs('2027-12'));
        $this->assertSame(['6010' => 85000, '6020' => 5350], $costs('2028-01'));
        $this->assertSame([16500 - 85000 - 5350 - 15000 - 12000, 16500 - 85000 - 5350, -503601 - 100850], [$is['2027-12']['net_income'], $is['2028-01']['net_income'], $is['2027']['net_income']]);

        $sheet = static fn (string $d): array => [$e['balance_sheets'][$d]['total_assets'], $e['balance_sheets'][$d]['total_liabilities'], $e['balance_sheets'][$d]['total_equity']];
        $this->assertSame([1566529, 386758, 1179771], $sheet('2027-12-31'));
        $this->assertSame([1452679, 386758, 1065921], $sheet('2028-01-31'));
        $this->assertSame([[5923055, 5923055], [4783829, 4783829]], array_map(static fn (string $d): array => [$e['trial_balances'][$d]['debit_total'], $e['trial_balances'][$d]['credit_total']], ['2027-12-31', '2028-01-31']));

        // What is owed, by age: not due, 1 to 30, 31 to 60, 61 to 90, over 90, credits, total; and payables beside it.
        $ages = array_map(static fn (array $q): array => [...array_values($q['total']), $q['payables_on_the_trial_balance']], $e['what_you_owe']);
        $this->assertSame(['2027-12-31' => [0, 0, 0, 0, 0, 0, 0, 0], '2028-01-03' => [0, 180000, 0, 0, 0, 0, 180000, 180000], '2028-01-31' => [0, 15000, 0, 0, 0, 0, 15000, 15000]], $ages);
        $this->assertSame([['bill' => 'Bill 13', 'vendor' => 'Ashgrove Accounting', 'due_date' => '2028-01-08', 'days_late' => 23, 'owed' => 15000]], $e['what_you_owe']['2028-01-31']['open_bills']);
        $this->assertSame(['INV-1056' => 174, 'INV-1059' => 119, 'INV-1060' => 0], array_column($e['receivables_by_age']['2027-12-31']['invoices'], 'days_past_due', 'number'));
        $this->assertSame([[33000, -15000], [16500, -15000]], array_values(array_map(static fn (array $a): array => [$a['totals']['total'], $a['totals']['credit']], $e['receivables_by_age'])));

        // What vendors were paid, and money out.
        $this->assertSame([85000 + 64200 + 12000 + 15000, 85000 + 40000], [$e['money_out']['2027-12']['total'], $e['money_out']['2028-01']['total']]);
        $this->assertSame([1272044 + 176200, 125000], [$e['paid_to_vendors']['2027']['totals']['total'], $e['paid_to_vendors']['2028']['totals']['total']]);
        $this->assertSame([618775, 64200, 60000, 221300], array_map(static fn (string $v): int => $e['paid_to_vendors']['2027']['rows'][$v]['total'], ['Cedar Lane Properties', 'Brightwater Mutual', 'Pellbrook Hosting', 'No vendor']));

        // The plan's own figures, every one typed from it.
        $this->assertCount(16, $e['plan_figures']);
        $this->assertSame([], array_filter($e['plan_figures'], static fn (array $q): bool => ! $q['agrees']));
    }

    public function test_the_close_of_2027_by_hand(): void
    {
        $e = self::expected();
        $close = $e['year_closes']['close-2027'];

        $this->assertSame(['trial_balance_balances' => true, 'drafts_dated_in_year' => 0, 'opening_entry_exists' => true, 'fingerprint_check_passes' => true], $close['checklist']);
        $this->assertSame(['2027-12-31', 236, 'J-0235', [5923055, 5923055], -604451, 0], [$close['closed_through'], $close['entries_posted'], $close['last_number'], $close['trial_balance_totals'], $close['net_income_of_the_year'], $close['closing_entries']]);
        $this->assertSame([["Owner's draw", '2027-12-31']], array_map(static fn (array $l): array => [$l['schedule'], $l['due_date']], $close['said_beside_it']['dates_still_due']));
        $this->assertSame(0, $close['said_beside_it']['bills_open']);

        // Retained earnings are worked out, never posted: 9,172.62 less the year's loss.
        $this->assertSame(['posted' => 0, 'earlier_years_net_income' => 917262 - 604451, 'retained_earnings' => 312811, 'net_income_this_year' => -73850], $e['retained_earnings']['2028-01-31']);

        // The refusal before it: one draft, the one made from the insurance schedule.
        $refused = array_column($e['not_posted'], null, 'key')['close-2027-with-a-draft'];
        $this->assertSame([1, ['journal draft 112']], [$refused['checklist_then']['drafts_dated_in_year'], $refused['drafts_named']]);
    }

    public function test_the_attempts_that_must_be_refused_or_answered_with_the_first_result(): void
    {
        $e = self::expected();
        $np = array_column($e['not_posted'], null, 'key');

        $this->assertEquals([21, ['refused' => 15, 'returns_existing' => 6]], [$e['counts']['not_posted'], $e['counts']['not_posted_by_outcome']]);
        $this->assertSame([
            'rent-dec-skipped-once-made' => 'date_answered',
            'rent-jan-before-it-is-due' => 'date_not_due_yet',
            'tuning-dec-from-an-old-window' => 'attempt_is_over',
            'hosting-dec-made-once-linked' => 'date_answered',
            'accrual-reversed-before-it' => 'reverse_on_not_after_entry',
            'accrual-reversed-the-same-day' => 'reverse_on_not_after_entry',
            'draw-with-no-amount' => 'amount_not_above_zero',
            'accrual-reversed-again' => 'already_reversed',
            'close-2027-with-a-draft' => 'checklist_failed',
            'accrual-with-one-date-closed' => 'date_in_closed_books',
            'draw-kept-on-its-closed-date' => 'date_in_closed_books',
            'draw-changed-from-an-old-page' => 'schedule_changed_elsewhere',
            'draw-made-once-skipped' => 'date_answered',
            'hosting-with-its-account-retired' => 'retired_account',
            'insurance-a-day-early' => 'not_a_schedule_date',
        ], array_map(static fn (array $q): string => implode(',', $q['refused_because']), array_filter($np, static fn (array $q): bool => $q['outcome'] === 'refused')));
        foreach ($np as $q) {
            $this->assertSame($q['refused_because'], $q['applying_it_would_break'], $q['key']);
            $this->assertTrue($q['wrote_nothing'], $q['key']);
        }
        // Each form sent twice returns what the first made, a void bill too.
        $this->assertSame([
            'rent-dec-in-two-windows' => 'Bill 10 (J-0221) and occurrence 1',
            'tuning-dec-in-two-windows' => 'invoice draft 17 and occurrence 2',
            'link-form-twice' => 'occurrence 4',
            'accrual-posted-twice' => 'journal draft 113 (J-0226 and J-0227)',
            'rent-jan-old-window-after-the-void' => 'Bill 11 (J-0229) and occurrence 7',
            'skip-form-twice' => 'occurrence 12',
        ], array_map(static fn (array $q): string => $q['returns'], array_filter($np, static fn (array $q): bool => $q['outcome'] === 'returns_existing')));
    }

    public function test_nothing_earlier_changed(): void
    {
        $e = self::expected();
        $bills = self::read('LarkspurBills/expected.json');

        foreach (['trial_balances', 'balance_sheets', 'receivables', 'payables', 'retained_earnings'] as $report) {
            $this->assertSame($bills[$report]['2027-11-30'], $e[$report]['2027-11-30'], $report);
        }
        $this->assertTrue($e['earlier_figures']['unchanged']);
        $this->assertSame(['year', 'invoicing', 'expenses', 'bank', 'bills'], array_keys($e['counts']['earlier_figures_compared']));
        $this->assertGreaterThan(3000, min($e['counts']['earlier_figures_compared']));
    }
}
