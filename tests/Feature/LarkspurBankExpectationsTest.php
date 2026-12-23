<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The bank fixture, written before any bank import code: Larkspur Piano
 * Service's bank lines, matches and statements, August and September 2027 (a
 * SYNTHETIC business and bank; every name, number and figure is invented),
 * continuing the fixtures in LarkspurYear, LarkspurInvoicing and
 * LarkspurExpenses, which it reads and never changes. Its expected figures
 * (LarkspurBank/expected.json) are what LarkspurBank/expectations.php works
 * out from bank.json, the statement files in LarkspurBank/files and the three
 * earlier inputs, so a change to the data cannot leave them stale. The figures
 * worked out by hand (LarkspurBank/WORKED.md) guard the script itself: each is
 * written out here as a number, not read from the script. The shape of
 * bank.json is checked here a second time with code of its own. No Books class
 * is used; bank import does not exist yet.
 */
class LarkspurBankExpectationsTest extends TestCase
{
    private static function read(string $file): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/'.$file)), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function input(): array
    {
        return self::read('LarkspurBank/bank.json');
    }

    private static function expected(): array
    {
        return self::read('LarkspurBank/expected.json');
    }

    public function test_expected_json_is_what_the_script_works_out(): void
    {
        $computed = require base_path('tests/Support/LarkspurBank/expectations.php');
        $json = json_encode($computed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame((string) file_get_contents(base_path('tests/Support/LarkspurBank/expected.json')), $json);
    }

    public function test_the_scripts_own_checks_pass(): void
    {
        // The three earlier stories posted again equal their expected.json up to July 31, 2027; every entry and the
        // ledger sum to zero; after every event every standing match agrees and every finished statement worked again
        // says the same; on every day the bank's balance is the books' less outstanding; each refused attempt breaks
        // exactly the rule it names and changes nothing.
        $checks = self::expected()['checks'];

        $this->assertSame(1552, $checks['total']);
        $this->assertSame([], $checks['failed']);
    }

    public function test_the_input_is_well_formed(): void
    {
        $b = self::input();
        $x = self::read('LarkspurExpenses/expected.json');

        $this->assertStringStartsWith('SYNTHETIC.', $b['about']);
        $this->assertSame([$x['counts']['entries'], $x['counts']['last_new_entry']], [$b['continues']['entries_before'], $b['continues']['last_entry_number']]);
        $this->assertSame('2027-08-02', $b['setup']['date']);
        $this->assertSame(5 * 1024 * 1024, $b['setup']['file_limit_bytes']);

        // Events: keys unique, in the order they are done; each amount in cents, a document's lines adding up to it.
        $types = ['bank_start', 'expense', 'invoice', 'payment', 'deposit', 'vendor_refund', 'transfer', 'import', 'typed_lines', 'import_removal', 'match', 'match_removal', 'rule', 'returned_payment', 'reconcile'];
        $done = ['setup' => $b['setup']['date']];
        $type = [];
        $previous = $b['setup']['date'];
        foreach ($b['events'] as $e) {
            $this->assertArrayNotHasKey($e['key'], $done);
            $this->assertContains($e['type'], $types);
            $this->assertGreaterThanOrEqual($previous, $e['done_on'], $e['key']);
            $this->assertLessThanOrEqual($e['done_on'], $e['date'] ?? $e['done_on'], $e['key']);
            $this->assertNotSame('', $e['what']);
            if (in_array($e['type'], ['expense', 'vendor_refund'], true)) {
                $this->assertSame($e['amount'], array_sum(array_column($e['lines'], 'amount')), $e['key']);
            }
            foreach ([...($e['bank_lines'] ?? []), ...(isset($e['from_line']) ? [$e['from_line']] : [])] as $l) {
                $this->assertContains($type[$l['import']] ?? null, ['import', 'typed_lines'], $e['key']);
            }
            foreach ([...($e['money'] ?? []), ...($e['payments'] ?? []), ...(isset($e['payment']) ? [$e['payment']] : [])] as $k) {
                $this->assertArrayHasKey($k, $done, $e['key']);
            }
            $previous = $done[$e['key']] = $e['done_on'];
            $type[$e['key']] = $e['type'];
        }
        $this->assertCount(51, $b['events']);

        // The files: each one named is stored, and nothing else is; the one over 5 MB is made by the test that needs it.
        $stored = array_map('basename', (array) glob(base_path('tests/Support/LarkspurBank/files/*')));
        $this->assertEqualsCanonicalizing(array_column($b['files'], 'file'), $stored);
        $this->assertCount(14, $stored);
        foreach ($stored as $f) {
            $this->assertLessThan(3000, filesize(base_path('tests/Support/LarkspurBank/files/'.$f)), $f);
        }

        // The attempts and the side readings: each names what it follows and, when refused, reasons that are explained.
        foreach ($b['not_posted'] as $np) {
            $this->assertArrayHasKey($np['after'], $done, $np['key']);
            $this->assertGreaterThanOrEqual($done[$np['after']], $np['attempted_on'], $np['key']);
            $this->assertSame($np['outcome'] === 'refused', $np['refused_because'] !== [], $np['key']);
            foreach ($np['refused_because'] as $reason) {
                $this->assertNotSame('', $b['conventions']['refusal_reasons'][$reason] ?? '', $np['key']);
            }
        }
        foreach ($b['side_readings'] as $s) {
            $this->assertArrayHasKey($s['after'], $done, $s['key']);
        }
        // Every form that acts on a bank line carries the line's attempt.
        foreach ([...$b['events'], ...array_column($b['not_posted'], 'match')] as $form) {
            foreach ($form['bank_lines'] ?? [] as $l) {
                $this->assertIsInt($l['attempt'] ?? null);
            }
        }

        // How the fixture reads what the plan left open is stated once in the conventions; WORKED.md and CONVENTIONS.md name each.
        $worked = (string) file_get_contents(base_path('tests/Support/LarkspurBank/WORKED.md'));
        $conventions = (string) file_get_contents(base_path('tests/Support/LarkspurBank/CONVENTIONS.md'));
        foreach (array_keys($b['conventions']) as $k) {
            if ($k !== 'about') {
                $this->assertStringContainsString('(`'.$k.'`)', $worked, $k);
                $this->assertStringContainsString('`'.$k.'`', $conventions, $k);
            }
        }
        $this->assertStringContainsString('**SYNTHETIC.**', $worked);
        $this->assertStringContainsString('## Choices the plan left open', $worked);

        // No path from any machine in the fixture's files.
        foreach (['bank.json', 'expectations.php', 'WORKED.md', 'CONVENTIONS.md', 'expected.json'] as $f) {
            $this->assertDoesNotMatchRegularExpression('/\b[A-Za-z]:[\\\\\/]|\/Users\/|\/home\//', (string) file_get_contents(base_path('tests/Support/LarkspurBank/'.$f)), $f);
        }
    }

    public function test_the_files_and_which_lines_are_new_by_hand(): void
    {
        $e = self::expected();
        $f = $e['files'];
        $amounts = static fn (string $file): array => array_column($f[$file]['lines'], 'amount');
        $imports = array_column($e['imports'], null, 'key');
        $groups = static fn (array $c): array => [$c['new'], $c['already_here'], $c['looks_alike']];

        $this->assertSame([-85000, -85000, 54856, -96885, -4365, 49500, -750], $amounts('checking-aug-a.csv'));
        $this->assertSame([-750, -750, -16500, -1500, -12500, -1200], $amounts('checking-aug-b.csv'));
        $this->assertSame([-12000, -35000, -1500], $amounts('checking-sep.csv'));
        $this->assertSame([-12000, -6420, 2000, 12500], $amounts('card-aug.ofx'));
        $this->assertSame([12000, 6420, -2000, -12500], $amounts('card-reversed.ofx'));
        $this->assertCount(12, $f['checking-aug.qfx']['lines']);
        $this->assertSame([407121, 374671, 326171, 374671, -16420], array_map(static fn (string $q): int => $f[$q]['bank_balance'], ['checking-aug-a.csv', 'checking-aug-b.csv', 'checking-sep.csv', 'checking-aug.qfx', 'card-aug.ofx']));
        // The first and the September file can be read month first or day first; the second, with August 16, cannot.
        $this->assertSame([true, false, true], [$f['checking-aug-a.csv']['date_order_asked'], $f['checking-aug-b.csv']['date_order_asked'], $f['checking-sep.csv']['date_order_asked']]);
        $this->assertSame(['2027-09-02', '2027-09-09', '2027-09-09'], array_column($f['checking-sep.csv']['lines'], 'date'));
        // Windows-1252: the degree sign and the curved apostrophe come out right.
        $this->assertSame(['Windows-1252', "CHECK N\u{00BA} 1207", "CUSTOMER\u{2019}S CHECK RETURNED 7719"], [$f['checking-sep.csv']['encoding'], $f['checking-sep.csv']['lines'][0]['description'], $f['checking-sep.csv']['lines'][1]['description']]);
        $this->assertSame([true, false], [$f['card-reversed.ofx']['signs_look_reversed'], $f['card-aug.ofx']['signs_look_reversed']]);

        // New, already here, looks alike.
        $this->assertSame([[7, 0, 0], [5, 1, 0], [4, 0, 0], [1, 0, 0], [1, 0, 0], [3, 0, 0]], array_map(static fn (array $i): array => $groups($i['counts']), array_values($imports)));
        // Six counts, adding up to the file's lines.
        foreach ([...$e['imports'], ...array_values($e['side_readings'])] as $i) {
            $this->assertCount(6, $i['counts']);
            $this->assertSame($i['lines'], array_sum($i['counts']));
        }
        $side = array_map(static fn (array $s): array => $groups($s['counts']), $e['side_readings']);
        $this->assertSame([
            'file-a-again' => [0, 7, 0], 'file-b-again' => [0, 6, 0], 'whole-month-qfx' => [0, 0, 12], 'reused-id' => [2, 0, 0],
            'card-reversed-before' => [4, 0, 0], 'card-one-unticked' => [3, 0, 0], 'card-reversed-after' => [0, 4, 0], 'card-again' => [0, 4, 0], 'file-b-after-august' => [0, 6, 0],
        ], $side);
        // The card's file with the refund unticked: left out by the person, and new again when the file is given again.
        $unticked = $e['side_readings']['card-one-unticked'];
        $this->assertSame([1, [3, 1], [1, 3, 0], [0, 4, 0]], [$unticked['counts']['left_out_by_the_person'], [$unticked['brought_in_later']['brought_in_first'], $unticked['brought_in_later']['brought_in_then']], $groups($unticked['brought_in_later']['counts']), $groups($unticked['brought_in_later']['given_once_more'])]);
        // The account is confirmed once each, by files nothing came in from; savings has no file. The key itself is step 7's.
        $this->assertSame(['whole-month-qfx', 'card-reversed-before'], array_keys(array_filter($e['side_readings'], static fn (array $s): bool => $s['account_asked'])));
        $this->assertSame(['1010 Checking' => '4410', '2010 Credit card' => '2216', '1020 Savings' => null], array_column($e['bank_accounts'], 'last_four', 'account'));
        $this->assertNotContains('checking-aug.qfx', array_column($e['imports'], 'file'));
        $this->assertSame([null, 'id_used_before'], array_column($e['side_readings']['reused-id']['each_line'], 'flag'));
        // Two parking charges alike: one identity, ordinals 1 and 2, from two files.
        $lines = array_column($e['bank_lines'], null, 'id');
        $this->assertSame([$lines[7]['identity'], 1, 2, 'import-checking-a', 'import-checking-b'], [$lines[8]['identity'], $lines[7]['ordinal'], $lines[8]['ordinal'], $lines[7]['import'], $lines[8]['import']]);
        $this->assertSame([21, 20], [$e['counts']['bank_lines'], $e['counts']['bank_lines_standing']]);
        // The card's number in a bank line is kept whole; only its last four are for the screen.
        $this->assertSame(['PAYMENT TO CARD 9900110022332216', ['2216']], [$lines[11]['description'], $f['checking-aug-b.csv']['lines'][4]['long_digit_runs_end']]);
    }

    public function test_the_documents_and_matches_by_hand(): void
    {
        $e = self::expected();
        $by = array_column($e['entries'], null, 'number');
        $lines = static fn (string $n): array => array_map(static fn (array $l): array => [$l['account'], $l['debit'], $l['credit']], $by[$n]['lines']);
        $m = array_column($e['matches'], null, 'key');

        $this->assertSame([174, 23, 197, 'J-0174', 'J-0196'], [$e['counts']['entries_before'], $e['counts']['entries_posted'], $e['counts']['entries'], $e['counts']['first_new_entry'], $e['counts']['last_new_entry']]);
        $this->assertSame(['customer_payment' => 4, 'deposit' => 3, 'expense' => 10, 'invoice' => 2, 'reversal' => 2, 'transfer' => 1, 'vendor_refund' => 1], $e['counts']['by_kind']);

        // Two checks into undeposited funds, then one deposit of 548.56: the bank first, one line a payment.
        $this->assertSame([['1050', 35000, 0], ['1200', 0, 35000]], $lines('J-0177'));
        $this->assertSame([['1010', 54856, 0], ['1050', 0, 35000], ['1050', 0, 19856]], $lines('J-0179'));
        $this->assertSame(['type' => 'deposit', 'id' => 1, 'event' => 'made'], $by['J-0179']['source']);
        // The payroll run once in the books, twice at the bank.
        $this->assertSame([['1010', 0, 101250], ['6200', 90000, 0], ['6210', 6885, 0], ['6220', 4365, 0]], $lines('J-0181'));
        $this->assertSame([[4, 5], ['J-0181 line 1'], -96885 - 4365, -101250], [$m['match-payroll']['bank_lines'], $m['match-payroll']['money_lines'], $m['match-payroll']['bank_side'], $m['match-payroll']['books_side']]);
        // Two payments in the books, one line at the bank.
        $this->assertSame([['J-0182 line 1', 'J-0183 line 1'], 49500, 33000 + 16500], [$m['match-two-payments']['money_lines'], $m['match-two-payments']['bank_side'], $m['match-two-payments']['books_side']]);
        // The parking by the rule; the second dated August 12 and recorded September 1.
        $this->assertSame([['1010', 0, 750], ['6030', 750, 0]], $lines('J-0189'));
        $this->assertSame(['2027-08-12', '2027-09-01', 'rule-parking', 'recorded'], [$by['J-0189']['date'], $by['J-0189']['posted_on'], $m['exp-parking-2']['rule'], $m['exp-parking-2']['made']]);
        // Pinecrest's check, straight to checking: the void's own line is the bank's.
        $this->assertSame([['1010', 0, 16500], ['1200', 16500, 0]], $lines('J-0190'));
        $this->assertSame(['2027-08-16', 'J-0183', ['J-0190 line 1']], [$by['J-0190']['date'], $by['J-0190']['reverses'], $m['return-pinecrest']['money_lines']]);
        // Hollis's check, through undeposited funds: the void, then the return out of checking, which is the bank's.
        $this->assertSame([['1050', 0, 35000], ['1200', 35000, 0]], $lines('J-0194'));
        $this->assertSame([['1010', 0, 35000], ['1050', 35000, 0]], $lines('J-0195'));
        $this->assertSame([['type' => 'deposit', 'id' => 3, 'event' => 'returned'], ['J-0195 line 1'], 'returned'], [$by['J-0195']['source'], $m['return-hollis']['money_lines'], $m['return-hollis']['made']]);
        // Savings interest, a deposit with no payments.
        $this->assertSame([['1020', 115, 0], ['8010', 0, 115]], $lines('J-0193'));
        // The two rents crossed and put right; check 1205 is the start's item; one transfer on two statements.
        $this->assertNotNull($m['match-crossed']['taken_off']);
        $this->assertSame([[1], [1], []], [$m['match-1205']['bank_lines'], $m['match-1205']['start_items'], $m['match-1205']['money_lines']]);
        $this->assertSame([['J-0187 line 1'], ['J-0187 line 2']], [$m['match-card-payment']['money_lines'], $m['match-card-paid']['money_lines']]);
        $this->assertSame([20, 19, ['matched' => 12, 'recorded' => 5, 'returned' => 2]], [$e['counts']['matches'], $e['counts']['matches_standing'], $e['counts']['matches_standing_by_made']]);
        foreach ($e['matches'] as $q) {
            $this->assertSame($q['bank_side'], $q['books_side'], $q['key']);
        }
        // T12's key: the line, the kind and the attempt.
        $this->assertSame(substr(hash('sha256', 'bank-line|7|expense|0'), 0, 32), $m['exp-parking-1']['request_key']);
    }

    public function test_balances_and_statements_by_hand(): void
    {
        $e = self::expected();
        $r = array_column($e['reconciliations'], null, 'key');
        $day = $e['bank_and_books_by_day']['accounts'];

        // The starts: 4,897.65 + 850.00 = 5,747.65.
        $this->assertSame([[574765, 489765], [458513, 458513], [-12500, -12500]], array_map(static fn (array $s): array => [$s['bank'], $s['books']], $e['bank_starts']));
        $this->assertSame(574765, 489765 + 85000);

        // Checking at the bank and in the books.
        $this->assertSame(574765 - 85000 - 85000 + 54856 - 96885 - 4365 + 49500 - 750 - 750 - 16500 - 1500 - 12500 - 1200, 374671);
        $this->assertSame(489765 - 85000 + 54856 - 101250 + 33000 + 16500 - 750 - 750 - 16500 - 1500 - 12500 - 12000 - 1200, 362671);
        $this->assertSame([374671, 362671, -12000, 0], $day['1010']['2027-08-31']);
        $this->assertSame([374671 - 12000 - 35000 - 1500, 362671 - 35000 - 1500, 0, 0], $day['1010']['2027-09-30']);
        $this->assertSame(326171, $day['1010']['2027-09-30'][0]);
        // On August 10 the two payments are in the books and not yet at the bank.
        $this->assertSame([358371, 407871, 49500, 0], $day['1010']['2027-08-10']);
        // The card: 125.00 + 120.00 + 64.20 - 20.00 - 125.00 = 164.20 owed. Savings: 4,585.13 + 1.15.
        $this->assertSame([-12500 - 12000 - 6420 + 2000 + 12500, -16420, 0, 0], $day['2010']['2027-08-31']);
        $this->assertSame([458628, 458513 + 115, 0, 0], $day['1020']['2027-08-31']);

        // The four statements: closing, books, outstanding, lines.
        $figures = static fn (array $q): array => [$q['closing'], $q['books'], $q['outstanding_total'], $q['straddling_total'], $q['bank_lines'], $q['last_entry_id']];
        $this->assertSame([374671, 362671, -12000, 0, 12, 193], $figures($r['rec-checking-aug']));
        $this->assertSame([-16420, -16420, 0, 0, 4, 193], $figures($r['rec-card-aug']));
        $this->assertSame([458628, 458628, 0, 0, 1, 194], $figures($r['rec-savings-aug']));
        $this->assertSame([326171, 326171, 0, 0, 15, 197], $figures($r['rec-checking-sep']));
        $this->assertSame(['J-0188'], array_column($r['rec-checking-aug']['outstanding'], 'entry'));

        // Statements the story does not hold, worked on copies of August's: bank, books, outstanding and its count, straddling.
        $this->assertSame([[374171, 362671, -12000, 1, -500], [374371, 362171, -12000, 1, 200], [374671, 362671, -12000, 1, 0], [374671, 363671, -11000, 2, 0]], array_values(array_map(static fn (array $c): array => [$c['bank'], $c['books'], $c['outstanding_total'], $c['outstanding_count'], $c['straddling_total']], $e['formula_cases'])));

        // Undeposited funds: 548.56 for a day, else nothing.
        $this->assertSame(['2027-08-04' => 54856], array_filter($e['undeposited_funds_by_day']));
        // Receivables: 1,113.36 + 330.00 + 165.00 - 350.00 - 198.56 - 330.00 - 165.00 + 165.00 = 729.80; then + 350.00.
        $this->assertSame(111336 + 33000 + 16500 - 35000 - 19856 - 33000 - 16500 + 16500, 72980);
        $this->assertSame(['by_contact' => ['Hollis Academy of Music' => 56480, 'Pinecrest Senior Living' => 16500], 'total' => 72980], $e['receivables']['2027-08-31']);
        $this->assertSame(['by_contact' => ['Hollis Academy of Music' => 91480, 'Pinecrest Senior Living' => 16500], 'total' => 107980], $e['receivables']['2027-09-30']);

        // The reports: net income -1,692.55 and -15.00; both trial balances 58,675.55 a side.
        $is = $e['income_statements'];
        $this->assertSame([49500 - 4420 - 214450 + 115, -1500], [$is['2027-08']['net_income'], $is['2027-09']['net_income']]);
        $this->assertSame(['6010' => 85000, '6030' => 1500, '6040' => 2700, '6100' => 12000, '6120' => 12000, '6200' => 90000, '6210' => 6885, '6220' => 4365], array_column($is['2027-08']['expenses'], 'amount', 'code'));
        foreach (['2027-08-31', '2027-09-30'] as $d) {
            $this->assertSame([5867555, 5867555], [$e['trial_balances'][$d]['debit_total'], $e['trial_balances'][$d]['credit_total']]);
        }
        $sheet = static fn (string $d): array => [$e['balance_sheets'][$d]['total_assets'], $e['balance_sheets'][$d]['total_liabilities'], $e['balance_sheets'][$d]['total_equity']];
        $this->assertSame([1898179, 347758, 1550421], $sheet('2027-08-31'));
        $this->assertSame([1896679, 347758, 1548921], $sheet('2027-09-30'));

        // The plan's own table, every row.
        $this->assertCount(32, $e['plan_figures']);
        $this->assertSame([], array_filter($e['plan_figures'], static fn (array $q): bool => ! $q['agrees']));
    }

    public function test_the_attempts_that_must_be_refused_left_out_or_answered_with_the_first_result(): void
    {
        $e = self::expected();
        $np = array_column($e['not_posted'], null, 'key');

        $this->assertSame([46, ['refused' => 35, 'returns_existing' => 10, 'left_out' => 1]], [$e['counts']['not_posted'], $e['counts']['not_posted_by_outcome']]);
        $this->assertSame([
            'start-a-cent-off' => 'start_does_not_agree',
            'reverse-journal-settled' => 'entry_settled',
            'void-hollis-in-deposit' => 'payment_in_deposit',
            'file-sign-in-page' => 'file_is_a_web_page',
            'file-investment-only' => 'file_investments_only',
            'file-canadian-dollars' => 'file_other_currency',
            'file-pdf-renamed' => 'file_is_a_pdf',
            'file-sign-on-error' => 'file_sign_on_error',
            'file-over-5-mb' => 'file_too_large',
            'file-amount-on-line-4' => 'amount_not_read',
            'card-file-for-checking' => 'file_of_another_kind',
            'money-line-twice' => 'money_line_matched',
            'bank-line-twice' => 'bank_line_matched',
            'form-of-an-earlier-attempt' => 'line_changed',
            'match-form-of-an-earlier-attempt' => 'line_changed',
            'start-item-by-its-line' => 'start_item_by_its_line',
            'settled-line-in-a-match' => 'money_line_settled',
            'void-rent-while-matched' => 'entry_matched',
            'take-off-import-with-match' => 'import_has_a_match',
            'file-other-account' => 'file_of_another_account',
            'bank-file-for-card' => 'file_of_another_kind',
            'finish-with-one-unmatched' => 'bank_line_unmatched',
            'closing-a-cent-off' => 'closing_balance_differs',
            'end-date-before-the-last' => 'end_date_not_later',
            'end-date-the-same' => 'end_date_not_later',
            'take-off-match-reconciled' => 'match_reconciled',
            'void-rent-reconciled' => 'entry_reconciled',
            'reverse-journal-under-a-statement' => 'entry_settled',
            'august-line-after-august' => 'date_in_reconciled_statement',
            'card-file-for-checking-again' => 'file_of_another_kind',
            'match-across-accounts' => 'another_account',
            'match-a-cent-off' => 'sides_not_equal',
            'void-deposit-under-a-return' => 'deposit_has_return,entry_reconciled',
            'void-return-row' => 'entry_matched,return_not_voided',
            'undo-august-under-september' => 'not_the_latest_statement',
        ], array_map(static fn (array $q): string => implode(',', $q['refused_because']), array_filter($np, static fn (array $q): bool => $q['outcome'] === 'refused')));
        $this->assertSame(4, $np['file-amount-on-line-4']['file_line']);
        // The file with two August lines after August is finished: read, both left out, nothing new, no row.
        $this->assertSame(['left_out', [], 2, 0], [$np['august-lines-in-a-file']['outcome'], $np['august-lines-in-a-file']['refused_because'], $np['august-lines-in-a-file']['counts']['in_a_reconciled_statement'], $np['august-lines-in-a-file']['counts']['new']]);
        foreach ($np as $q) {
            $this->assertSame($q['outcome'] === 'left_out' ? ['date_in_reconciled_statement'] : $q['refused_because'], $q['applying_it_would_break'], $q['key']);
        }
        // Each form sent twice returns what the first made.
        $this->assertSame([
            'start-form-twice' => 'bank start 1', 'deposit-form-twice' => 'Deposit 1 (J-0179)', 'import-form-twice' => 'import 1', 'match-removal-twice' => 'match removal 1', 'match-form-twice' => 'match 2',
            'record-form-twice' => 'Expense 26 (J-0185) and match 7', 'return-form-twice' => 'void 6 (J-0190)', 'reconcile-form-twice' => 'reconciliation 1', 'import-removal-twice' => 'import removal 1',
            'return-hollis-twice' => 'void 7 (J-0194) and Return 3 (J-0195)',
        ], array_map(static fn (array $q): string => $q['returns'], array_filter($np, static fn (array $q): bool => $q['outcome'] === 'returns_existing')));

        // The earlier fixtures are untouched: July 31, 2027 here is the expenses fixture's own figure.
        $this->assertSame(self::read('LarkspurExpenses/expected.json')['trial_balances']['2027-07-31'], $e['trial_balances']['2027-07-31']);
        $this->assertSame(['year' => 3791, 'invoicing' => 776, 'expenses' => 2627], $e['counts']['earlier_figures_compared']);
    }
}
