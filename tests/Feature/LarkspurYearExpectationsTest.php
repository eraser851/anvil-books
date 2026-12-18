<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Tests\TestCase;

/**
 * The ledger fixture, written before any ledger code: Larkspur Piano Service's
 * books from the move-in on January 1, 2026 to January 31, 2027 (a SYNTHETIC
 * business; every name and figure is invented). Its expected figures
 * (LarkspurYear/expected.json) are what LarkspurYear/expectations.php works
 * out from year.json alone, so a change to the data cannot leave them stale.
 * The figures worked out by hand (LarkspurYear/WORKED.md) guard the script
 * itself: each is written out here as a number, not read from the script. The
 * shape of year.json is checked here a second time with code of its own. No
 * Books class is used; the ledger does not exist yet.
 */
class LarkspurYearExpectationsTest extends TestCase
{
    private static function year(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurYear/year.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function expected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurYear/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_expected_json_is_what_the_script_works_out(): void
    {
        $computed = require base_path('tests/Support/LarkspurYear/expectations.php');
        $json = json_encode($computed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame((string) file_get_contents(base_path('tests/Support/LarkspurYear/expected.json')), $json);
    }

    public function test_the_scripts_own_checks_pass(): void
    {
        // Every entry and the whole ledger sum to zero; the equation holds on all 396 days; each reversal
        // restores every balance; every report agrees with a second way of working it out; the business's
        // own facts (sales tax, the loan, insurance, depreciation) hold; each refused case breaks exactly
        // the rules it names.
        $checks = self::expected()['checks'];

        $this->assertSame(984, $checks['total']);
        $this->assertSame([], $checks['failed']);
    }

    public function test_the_fixture_is_well_formed(): void
    {
        $y = self::year();

        $this->assertStringStartsWith('SYNTHETIC.', $y['about']);

        // The chart: digit-only codes of 3 to 6, unique; subtypes from the plan's fixed list, matching the type; one account per role.
        $codes = array_column($y['accounts'], 'code');
        $this->assertSame(count($codes), count(array_unique($codes)));
        foreach ($y['accounts'] as $a) {
            $this->assertMatchesRegularExpression('/^[0-9]{3,6}$/', $a['code']);
            $this->assertArrayHasKey($a['type'], $y['account_types']);
            $this->assertSame($a['type'], $y['subtypes'][$a['subtype']], $a['code']);
            $this->assertSame(in_array($a['subtype'], ['accumulated_depreciation', 'owners_draws'], true), $a['contra'], $a['code']);
        }
        $roles = array_values(array_filter(array_column($y['accounts'], 'role')));
        $this->assertSame(['undeposited_funds', 'card_processor_clearing', 'receivables', 'payables', 'sales_tax_payable', 'retained_earnings', 'opening_balance_equity'], $roles);
        $this->assertSame(19, count($y['subtypes']));

        // Contacts: each a customer or a vendor, keys unique.
        $contacts = array_column($y['contacts'], null, 'key');
        $this->assertCount(count($y['contacts']), $contacts);
        foreach ($contacts as $c) {
            $this->assertTrue($c['is_customer'] || $c['is_vendor']);
        }

        // Entries: keys unique; posted in date order of posting; every account and contact exists;
        // amounts whole cents; a reversal names an earlier entry and carries no lines of its own.
        $known = array_column($y['accounts'], null, 'code');
        $keys = [];
        $previous = '';
        foreach ($y['entries'] as $e) {
            $this->assertArrayNotHasKey($e['key'], $keys);
            $this->assertGreaterThanOrEqual($previous, $e['posted_on'], $e['key']);
            $previous = $e['posted_on'];
            if ($e['kind'] === 'reversal') {
                $this->assertArrayHasKey($e['reverses'], $keys);
                $this->assertArrayNotHasKey('lines', $e);
            } else {
                foreach ($e['lines'] as $l) {
                    $this->assertArrayHasKey($l['account'], $known, $e['key']);
                    $this->assertIsInt($l['amount']);
                    $this->assertNotSame(0, $l['amount']);
                    if (isset($l['contact'])) {
                        $this->assertArrayHasKey($l['contact'], $contacts, $e['key']);
                    }
                }
                $this->assertSame(0, array_sum(array_column($e['lines'], 'amount')), $e['key']);
            }
            $keys[$e['key']] = $e;
        }
        $this->assertSame('opening', $y['entries'][0]['kind']);
        $this->assertSame($y['business']['books_start'], $y['entries'][0]['date']);

        // The locks, worked out here on their own: no entry is dated on or before the lock in force when it posts,
        // and each lock change sits between the entry it follows and the next.
        $after = [];
        foreach ($y['lock_changes'] as $lc) {
            $after[$lc['after_entry']][] = $lc;
        }
        $lock = null;
        foreach ($y['entries'] as $i => $e) {
            if ($lock !== null) {
                $this->assertGreaterThan($lock, $e['date'], $e['key'].' is dated in closed books');
            }
            foreach ($after[$e['key']] ?? [] as $lc) {
                $this->assertGreaterThanOrEqual($e['posted_on'], $lc['changed_on']);
                if (isset($y['entries'][$i + 1])) {
                    $this->assertLessThanOrEqual($y['entries'][$i + 1]['posted_on'], $lc['changed_on']);
                }
                $this->assertSame((new DateTimeImmutable($lc['closed_through']))->format('Y-m-t'), $lc['closed_through']);
                $lock = $lc['closed_through'];
            }
        }
        $this->assertSame('2026-12-31', $lock);

        // The cases that must not post are kept apart from the ledger; each names what it follows and why it fails,
        // every reason being one the conventions name and say in words.
        foreach ($y['not_posted'] as $np) {
            $this->assertArrayNotHasKey($np['key'], $keys);
            $this->assertTrue(isset($keys[$np['after']]) || in_array($np['after'], array_column($y['lock_changes'], 'key'), true));
            $this->assertContains($np['outcome'], ['refused', 'returns_existing']);
            $this->assertSame($np['outcome'] === 'refused', $np['refused_because'] !== []);
            foreach ($np['refused_because'] as $reason) {
                $this->assertNotSame('', $y['conventions']['refusal_reasons'][$reason] ?? '', $np['key']);
            }
        }

        // Every choice the plan left open is stated once in the conventions, and WORKED.md names each.
        $worked = (string) file_get_contents(base_path('tests/Support/LarkspurYear/WORKED.md'));
        foreach (array_keys($y['conventions']) as $k) {
            if ($k !== 'about') {
                $this->assertStringContainsString('(`'.$k.'`)', $worked, $k);
            }
        }
    }

    public function test_the_opening_balances_by_hand(): void
    {
        $e = self::expected();

        // The plan's opening trial balance, unchanged: $44,255.55 each side.
        $this->assertSame([4425555, 4425555], [$e['trial_balances']['2026-01-01']['debit_total'], $e['trial_balances']['2026-01-01']['credit_total']]);
        // Assets $41,105.55 = liabilities $9,737.95 + opening balance equity $31,367.60.
        $bs = $e['balance_sheets']['2026-01-01'];
        $this->assertSame([4110555, 973795, 3136760], [$bs['total_assets'], $bs['total_liabilities'], $bs['total_equity']]);
        $this->assertSame(['Westbrook Community Choir' => 215000, 'Tamsin Okafor' => 126500], $e['receivables']['2026-01-01']['by_contact']);
        $this->assertSame(['Keyline Parts Supply' => 64210], $e['payables']['2026-01-01']['by_contact']);
        $this->assertSame('OB-0001', $e['entries'][0]['number']);
    }

    public function test_2026_by_hand(): void
    {
        $e = self::expected();
        $is = $e['income_statements']['2026'];

        // Income: tuning $19,305.00 + repairs $11,255.00 + parts $3,507.00 = $34,067.00.
        $this->assertSame([1930500, 1125500, 350700, 3406700], [...array_column($is['income'], 'amount'), $is['total_income']]);
        // Less parts used $4,125.20: gross profit $29,941.80.
        $this->assertSame([412520, 2994180], [$is['total_cost_of_sales'], $is['gross_profit']]);
        // Expenses $20,509.16; interest earned $85.13; interest paid $345.15.
        $this->assertSame([2050916, 8513, 34515], [$is['total_expenses'], $is['total_other_income'], $is['total_other_expenses']]);
        // Net income $29,941.80 - $20,509.16 + $85.13 - $345.15 = $9,172.62.
        $this->assertSame(917262, $is['net_income']);
        // Each month carries its own utilities bill, so the months and quarters stand on their own.
        $months = array_map(static fn (int $m): string => sprintf('2026-%02d', $m), range(1, 12));
        $utilities = [21480, 20535, 18860, 16625, 15490, 17470, 19240, 19815, 17130, 18265, 20510, 23775];
        $this->assertSame($utilities, array_map(static fn (string $m): int => self::line($e['income_statements'][$m]['expenses'], '6065'), $months));
        $this->assertSame(229195, array_sum($utilities));
        $this->assertSame([946, -39121, -72753, 95662, 76516, 80332, 113695, 139676, 278755, 136786, 96134, 10634], array_map(static fn (string $m): int => $e['income_statements'][$m]['net_income'], $months));
        // Q1 $9.46 - $391.21 - $727.53 = ($1,109.28); Q2 $956.62 + $765.16 + $803.32 = $2,525.10;
        // Q3 $1,136.95 + $1,396.76 + $2,787.55 = $5,321.26; Q4 $1,367.86 + $961.34 + $106.34 = $2,435.54; together $9,172.62.
        $this->assertSame([-110928, 252510, 532126, 243554], array_map(static fn (string $q): int => $e['income_statements'][$q]['net_income'], ['2026-Q1', '2026-Q2', '2026-Q3', '2026-Q4']));
        $this->assertSame(917262, -110928 + 252510 + 532126 + 243554);

        // The year-end trial balance: $78,288.87 each side.
        $this->assertSame([7828887, 7828887], [$e['trial_balances']['2026-12-31']['debit_total'], $e['trial_balances']['2026-12-31']['credit_total']]);

        // The year-end balance sheet: assets $23,499.36 = liabilities $4,459.14 + equity $19,040.22
        // (opening balance equity $31,367.60 + owner's capital $3,000.00 - draws $24,500.00 + net income $9,172.62).
        $bs = $e['balance_sheets']['2026-12-31'];
        $this->assertSame([2349936, 445914, 1904022, 0, 917262], [$bs['total_assets'], $bs['total_liabilities'], $bs['total_equity'], $bs['retained_earnings'], $bs['net_income_this_year']]);
        $this->assertSame(3136760 + 300000 - 2450000 + 917262, $bs['total_equity']);

        // Pinecrest overpaid by $54.88 in March: a credit on its receivable until May's invoice of $856.20 uses it, leaving $801.32, paid June 22.
        $this->assertSame(-5488, $e['receivables']['2026-03-31']['by_contact']['Pinecrest Senior Living']);
        $this->assertSame(-5488, $e['receivables']['2026-04-30']['by_contact']['Pinecrest Senior Living']);
        $this->assertSame(85620 - 5488, $e['receivables']['2026-05-31']['by_contact']['Pinecrest Senior Living']);
        // Owed at the year end.
        $this->assertSame(211980, $e['receivables']['2026-12-31']['total']);
        // Owed to vendors: Keyline's December parts bill and Cedar Lane's December utilities, the late bill.
        $this->assertSame(['Keyline Parts Supply' => 28495, 'Cedar Lane Properties' => 23775], $e['payables']['2026-12-31']['by_contact']);
    }

    public function test_reversals_numbers_and_closes_by_hand(): void
    {
        $e = self::expected();
        $by = array_column($e['entries'], null, 'key');

        // The mistake of February 12 and its reversal; the June accrual and its reversal on July 1.
        $this->assertSame([$by['feb-fuel-mistake-reversed']['number'], $by['feb-fuel-mistake']['number']], [$by['feb-fuel-mistake']['reversed_by'], $by['feb-fuel-mistake-reversed']['reverses']]);
        $this->assertSame($by['jun-utilities-accrual']['number'], $by['jul-utilities-accrual-reversed']['reverses']);
        $this->assertSame('2026-07-01', $by['jul-utilities-accrual-reversed']['date']);
        // Utilities: June's $174.70 counts in June by its accrual; in July the reversal and June's late bill cancel, leaving July's own $192.40.
        $this->assertSame([17470, 19240], [self::line($e['income_statements']['2026-06']['expenses'], '6065'), self::line($e['income_statements']['2026-07']['expenses'], '6065')]);
        // March's card charges (J-0045), dated in books closed through March 31, are reversed on April 24, in open books, and posted again.
        $this->assertSame(['J-0045', '2026-03-24', 'J-0054', '2026-04-24', 'J-0055'], [$by['mar-card']['number'], $by['mar-card']['date'], $by['mar-card']['reversed_by'], $by['apr-mar-card-reversed']['date'], $by['apr-mar-card-corrected']['number']]);
        $this->assertSame('2026-03-31', $e['lock_changes'][0]['closed_through']);
        // March keeps the mistake ($120.00 under office supplies); April carries the correction; neither month's net income moves.
        $this->assertSame([12000, 0], [self::line($e['income_statements']['2026-03']['expenses'], '6050'), self::line($e['income_statements']['2026-03']['expenses'], '6070')]);
        $this->assertSame([-12000, 12000], [self::line($e['income_statements']['2026-04']['expenses'], '6050'), self::line($e['income_statements']['2026-04']['expenses'], '6070')]);

        // 111 journal numbers with no gap, the late December bill the last of them though dated in 2026.
        $this->assertSame(['count' => 111, 'first' => 'J-0001', 'last' => 'J-0111'], $e['numbering']['journal']);
        $this->assertSame(['J-0111', '2026-12-31', '2027-01-22'], [$by['2026-dec-late-utilities']['number'], $by['2026-dec-late-utilities']['date'], $by['2026-dec-late-utilities']['posted_on']]);
        $this->assertSame(['J-0109', 'J-0110'], [$by['2027-jan-rent']['number'], $by['2027-jan-sales-tax']['number']]);

        // The year closed with net income $9,410.37, reopened for December's $237.75 utilities bill, closed again at $9,172.62.
        $this->assertSame(941037, $e['year_closes']['year-close-2026']['net_income_of_the_year']);
        $this->assertSame(917262, $e['year_closes']['year-close-2026-again']['net_income_of_the_year']);
        $this->assertSame(941037 - 23775, 917262);
        $this->assertSame(['2026-03-31', '2026-06-30', '2026-09-30', '2026-12-31', '2026-11-30', '2026-12-31'], array_column($e['lock_changes'], 'closed_through'));
        $refused = array_column($e['not_posted'], null, 'key');
        $this->assertSame(['date_in_closed_books'], $refused['december-after-year-close']['refused_because']);
        $this->assertSame(['date_in_closed_books'], $refused['reverse-into-closed']['refused_because']);
        $this->assertSame(['contact_required'], $refused['payable-without-contact']['refused_because']);
        $this->assertSame('J-0004', $refused['repeated-source']['returns']);
    }

    public function test_the_new_year_by_hand(): void
    {
        $e = self::expected();

        // December 31, 2026: all of the year is net income this year. January 2027: it has become retained earnings, worked out; nothing was posted to close the year.
        $this->assertSame(['posted' => 0, 'earlier_years_net_income' => 0, 'retained_earnings' => 0, 'net_income_this_year' => 917262], $e['retained_earnings']['2026-12-31']);
        $this->assertSame(['posted' => 0, 'earlier_years_net_income' => 917262, 'retained_earnings' => 917262, 'net_income_this_year' => -85000], $e['retained_earnings']['2027-01-31']);
        $this->assertSame([917262, -85000], [$e['balance_sheets']['2027-01-31']['retained_earnings'], $e['balance_sheets']['2027-01-31']['net_income_this_year']]);
        // January 31, 2027's trial balance: $53,257.36 each side, retained earnings among the credits, rent the only expense.
        $tb = array_column($e['trial_balances']['2027-01-31']['rows'], null, 'code');
        $this->assertSame([5325736, 5325736], [$e['trial_balances']['2027-01-31']['debit_total'], $e['trial_balances']['2027-01-31']['credit_total']]);
        $this->assertSame(917262, $tb['3800']['credit']);
        $this->assertSame(['6010' => 85000], array_map(static fn (array $r): int => $r['debit'], array_filter($tb, static fn (string $c): bool => $c >= '4000', ARRAY_FILTER_USE_KEY)));
        // A closed year's income statement still reads its own accounts.
        $this->assertSame(917262, $e['income_statements']['2026']['net_income']);
        // The accounting equation on the first and last day.
        $this->assertSame([4110555, 973795, 3136760], $e['equation_by_day']['days']['2026-01-01']);
        $this->assertSame([2259736, 440714, 1819022], $e['equation_by_day']['days']['2027-01-31']);
        $this->assertCount(396, $e['equation_by_day']['days']);
    }

    private static function line(array $rows, string $code): int
    {
        foreach ($rows as $r) {
            if ($r['code'] === $code) {
                return $r['amount'];
            }
        }

        return 0;
    }
}
