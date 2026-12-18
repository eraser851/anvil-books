<?php

/*
 * Larkspur Piano Service, 2026 and January 2027: the ledger fixture's
 * expected figures, worked out from year.json alone (BOOKS_FRAMEWORK_PLAN.md,
 * section L). The business and every figure are SYNTHETIC.
 *
 * Like Anvil Keep's fixture scripts, this one uses none of Books' classes and
 * no framework, so it cannot share a mistake with the engine it checks. Money
 * is whole cents in PHP integers: nothing is multiplied by a fraction except
 * the two business facts it checks (8% sales tax on whole-dollar parts and the
 * loan's 0.5% a month, both in integer arithmetic), and no float appears.
 *
 *     php tests/Support/LarkspurYear/expectations.php          writes expected.json
 *     php tests/Support/LarkspurYear/expectations.php --check  fails if expected.json is stale or a check fails
 *
 * Required from PHP, it returns the figures as an array.
 *
 * The rules (the plan's sections C to H, on Tony's approval of F1 to F26):
 *
 * - B1 One signed amount per line, plus a debit and minus a credit (F8). An
 *   entry balances when its lines add up to zero; it has at least two lines,
 *   no line of zero, and no line on an unknown account or one already retired.
 *   A line on receivables or payables names a contact: the fixture's own rule
 *   (year.json's conventions), not one of the plan's refusals.
 * - B2 A reversal is a new entry with every line of the original turned
 *   around, dated on or after it; one per entry (section E).
 * - B3 Numbers are given at posting, in posting order, gapless per sequence
 *   (F12). Which sequence each kind uses, prefixes, padding and yearly reset
 *   come from year.json's conventions.
 * - B4 Nothing dated on or before the lock date in force when it is posted is
 *   posted, and no reversal is dated on or before it; an entry dated in closed
 *   books can still be reversed by a new entry dated after the lock date.
 *   Nothing but the opening entry is dated before the books' start; the
 *   opening entry is not reversed once its date is closed (sections E, F, G).
 * - B5 A balance is the sum of an account's lines dated on or before the
 *   date. Income and expense accounts count from the start of the fiscal year
 *   of the date (the trial balance and the general ledger, section H).
 * - B6 Retained earnings are worked out, never posted (F10): whatever is
 *   posted to the retained earnings account, plus the net income of every
 *   earlier fiscal year. "Net income this year" is its own line.
 * - B7 Reports show amounts on the account's normal side: the trial balance in
 *   a Debit or Credit column; statements as plain amounts, a negative amount
 *   meaning brackets (a contra account, or a balance on the other side).
 * - B8 Receivables and payables by contact are the lines on the accounts with
 *   the receivables and payables roles, summed by the contact they name.
 *
 * Every invariant is checked here, not assumed: each entry and the whole
 * ledger sum to zero, the accounting equation holds on every day, every
 * reversal restores every balance, each report's totals agree with a second
 * way of working them out, and each refused case breaks exactly the rules it
 * says. A failed check is listed in expected.json under "checks".
 */

$larkspur = (static function (): array {
    $y = json_decode((string) file_get_contents(__DIR__.'/year.json'), true, 512, JSON_THROW_ON_ERROR);

    $checks = [];
    $check = static function (string $name, bool $ok) use (&$checks): void {
        $checks[] = ['name' => $name, 'ok' => $ok];
    };

    // ---------------------------------------------------------------- the chart
    $types = $y['account_types'];
    $accounts = [];
    foreach ($y['accounts'] as $a) {
        $accounts[$a['code']] = $a;
    }
    ksort($accounts, SORT_STRING);
    $roleAccount = [];
    foreach ($accounts as $code => $a) {
        if ($a['role'] !== null) {
            $roleAccount[$a['role']] = (string) $code;
        }
    }
    $contacts = [];
    foreach ($y['contacts'] as $c) {
        $contacts[$c['key']] = $c;
    }
    $isPl = static fn (string $code): bool => in_array($accounts[$code]['type'], ['income', 'expense'], true);

    // ---------------------------------------------------------------- posting
    $conv = $y['conventions'];
    $books = $y['business'];
    $start = $books['books_start'];
    $fyStartMonth = $books['fiscal_year_start_month'];
    $fyStart = static function (string $date) use ($fyStartMonth): string {
        $yr = (int) substr($date, 0, 4);
        $mo = (int) substr($date, 5, 2);
        if ($mo < $fyStartMonth) {
            $yr--;
        }

        return sprintf('%04d-%02d-01', $yr, $fyStartMonth);
    };
    $isMonthEnd = static fn (string $d): bool => (new DateTimeImmutable($d))->format('t') === substr($d, 8, 2);

    $lockAfter = [];
    foreach ($y['lock_changes'] as $lc) {
        $lockAfter[$lc['after_entry']][] = $lc;
    }

    $entries = [];
    $byKey = [];
    $bySource = [];
    $next = [];
    $lock = null;
    $lockLog = [];
    $snapshots = [];
    $closedReversed = [];
    $contactRequired = array_map(static fn (string $role): string => $roleAccount[$role], $conv['contact_required_on_role_accounts']);
    $violations = static function (array $e, ?string $lock, array $byKey, ?array $reversed = null) use ($accounts, $start, $contactRequired): array {
        // The rules a posting breaks (B1, B4), from the state it is posted in.
        $why = [];
        if ($e['kind'] === 'reversal') {
            if ($reversed === null) {
                return ['unknown_entry'];
            }
            if ($reversed['reversed_by'] !== null) {
                $why[] = 'already_reversed';
            }
            if ($e['date'] < $reversed['date']) {
                $why[] = 'reversal_before_original';
            }
            if ($reversed['kind'] === 'opening' && $lock !== null && $reversed['date'] <= $lock) {
                $why[] = 'opening_entry_locked';
            }
        } else {
            $lines = $e['lines'];
            if (count($lines) < 2) {
                $why[] = 'fewer_than_two_lines';
            }
            if (array_sum(array_column($lines, 'amount')) !== 0) {
                $why[] = 'unbalanced';
            }
            foreach ($lines as $l) {
                if ($l['amount'] === 0) {
                    $why[] = 'zero_amount';
                }
                if (! isset($accounts[$l['account']])) {
                    $why[] = 'unknown_account';
                } elseif (($accounts[$l['account']]['retired_on'] ?? null) !== null && $accounts[$l['account']]['retired_on'] <= $e['posted_on']) {
                    $why[] = 'retired_account';
                }
                if (in_array($l['account'], $contactRequired, true) && ($l['contact'] ?? null) === null) {
                    $why[] = 'contact_required';
                }
            }
            if ($e['kind'] !== 'opening' && $e['date'] < $start) {
                $why[] = 'before_books_start';
            }
        }
        if ($lock !== null && $e['date'] <= $lock) {
            $why[] = 'date_in_closed_books';
        }

        return array_values(array_unique($why));
    };

    foreach ($y['entries'] as $i => $e) {
        $id = $i + 1;
        $reversed = isset($e['reverses']) ? ($byKey[$e['reverses']] ?? null) : null;
        $why = $violations($e, $lock, $byKey, $reversed === null ? null : $entries[$reversed]);
        $check('entry '.$e['key'].' breaks no rule when posted', $why === []);
        if ($e['kind'] === 'reversal' && $why === [] && $lock !== null && $entries[$reversed]['date'] <= $lock) {
            $closedReversed[] = $e['key'];
        }

        if ($e['kind'] === 'reversal') {
            $lines = array_map(static fn (array $l): array => ['account' => $l['account'], 'amount' => -$l['amount'], 'contact' => $l['contact']], $entries[$reversed]['lines']);
            $entries[$reversed]['reversed_by'] = $id;
        } else {
            $lines = array_map(static fn (array $l): array => ['account' => $l['account'], 'amount' => $l['amount'], 'contact' => $l['contact'] ?? null], $e['lines']);
        }
        foreach ($lines as $n => $l) {
            $lines[$n] = ['line_no' => $n + 1] + $l;
        }

        $seq = $conv['sequence_for_kind'][$e['kind']];
        $s = $conv['sequences'][$seq];
        $seqYear = $s['yearly_reset'] ? substr($e['date'], 0, 4) : '0';
        $n = $next[$seq][$seqYear] = ($next[$seq][$seqYear] ?? 0) + 1;
        $number = $s['prefix'].($s['yearly_reset'] ? $seqYear.'-' : '').str_pad((string) $n, $s['padding'], '0', STR_PAD_LEFT);

        $src = $e['source'];
        $srcKey = $src['type'].'#'.$src['id'].'#'.$src['event'];
        $check('entry '.$e['key'].' has a source event not posted before', ! isset($bySource[$srcKey]));
        $bySource[$srcKey] = $id;

        $entries[$id] = [
            'id' => $id,
            'key' => $e['key'],
            'number' => $number,
            'sequence' => $seq,
            'kind' => $e['kind'],
            'date' => $e['date'],
            'posted_on' => $e['posted_on'],
            'source' => $src,
            'memo' => $e['memo'],
            'reverses' => $reversed,
            'reversed_by' => null,
            'lines' => $lines,
        ];
        $byKey[$e['key']] = $id;

        foreach ($lockAfter[$e['key']] ?? [] as $lc) {
            $lockLog[] = ['key' => $lc['key'], 'after_entry' => $number, 'changed_on' => $lc['changed_on'], 'kind' => $lc['kind'], 'closed_through_before' => $lock, 'closed_through' => $lc['closed_through'], 'fiscal_year' => $lc['fiscal_year'], 'reason' => $lc['reason']];
            $check('lock change '.$lc['key'].' is at a month end', $lc['closed_through'] === null || $isMonthEnd($lc['closed_through']));
            if ($lc['kind'] === 'reopen') {
                $check('lock change '.$lc['key'].' lowers the lock and gives a reason', $lc['closed_through'] < $lock && trim((string) $lc['reason']) !== '');
            } else {
                $check('lock change '.$lc['key'].' raises the lock', $lock === null || $lc['closed_through'] > $lock);
            }
            $lock = $lc['closed_through'];
            if ($lc['kind'] === 'year_close') {
                $snapshots[$lc['key']] = ['entries_through' => $id, 'closed_through' => $lock, 'checklist' => $lc['checklist']];
            }
        }
    }
    $check('every lock change sits after an entry of the ledger', count($lockLog) === count($y['lock_changes']));
    // An entry dated in closed books is still reversed, by an entry dated after the lock date (section F).
    $check('at least one entry dated in closed books is reversed by an entry dated in open books', $closedReversed !== []);

    // Final state for reading figures.
    $allLines = [];
    foreach ($entries as $e) {
        foreach ($e['lines'] as $l) {
            $allLines[] = $l + ['entry' => $e['id'], 'date' => $e['date']];
        }
    }
    usort($allLines, static fn (array $a, array $b): int => [$a['date'], $a['entry'], $a['line_no']] <=> [$b['date'], $b['entry'], $b['line_no']]);

    // ---------------------------------------------------------------- balances
    // Path A: account by account from the lines.
    $sumLines = static function (array $lines, ?string $from, string $to): array {
        $out = [];
        foreach ($lines as $l) {
            if ($l['date'] <= $to && ($from === null || $l['date'] >= $from)) {
                $out[$l['account']] = ($out[$l['account']] ?? 0) + $l['amount'];
            }
        }

        return $out;
    };
    $netIncome = static function (array $lines, string $from, string $to) use ($isPl): int {
        $t = 0;
        foreach ($lines as $l) {
            if ($l['date'] >= $from && $l['date'] <= $to && $isPl($l['account'])) {
                $t -= $l['amount'];
            }
        }

        return $t;
    };
    $retained = static function (array $lines, string $date) use ($fyStart, $netIncome, $roleAccount, $start, $sumLines): array {
        $fy = $fyStart($date);
        $posted = -($sumLines($lines, null, $date)[$roleAccount['retained_earnings']] ?? 0);
        $earlier = $fy > $start ? $netIncome($lines, '0000-01-01', (new DateTimeImmutable($fy))->modify('-1 day')->format('Y-m-d')) : 0;

        return ['posted' => $posted, 'earlier_years_net_income' => $earlier, 'retained_earnings' => $posted + $earlier, 'net_income_this_year' => $netIncome($lines, $fy, $date)];
    };
    // Signed (debit plus) balance of each account as the reports read it (B5, B6).
    $reportBalances = static function (array $lines, string $date) use ($accounts, $isPl, $fyStart, $sumLines, $retained, $roleAccount): array {
        $all = $sumLines($lines, null, $date);
        $year = $sumLines($lines, $fyStart($date), $date);
        $out = [];
        foreach ($accounts as $code => $a) {
            $out[$code] = $isPl($code) ? ($year[$code] ?? 0) : ($all[$code] ?? 0);
        }
        $out[$roleAccount['retained_earnings']] = -$retained($lines, $date)['retained_earnings'];

        return $out;
    };

    $trialBalance = static function (array $lines, string $date) use ($accounts, $reportBalances): array {
        $rows = [];
        $dr = $cr = 0;
        foreach ($reportBalances($lines, $date) as $code => $b) {
            if ($b === 0) {
                continue;
            }
            $rows[] = ['code' => (string) $code, 'name' => $accounts[$code]['name'], 'debit' => $b > 0 ? $b : 0, 'credit' => $b < 0 ? -$b : 0];
            $b > 0 ? $dr += $b : $cr -= $b;
        }

        return ['rows' => $rows, 'debit_total' => $dr, 'credit_total' => $cr];
    };

    $subtypeOrder = array_keys($y['subtypes']);
    $balanceSheet = static function (array $lines, string $date) use ($accounts, $sumLines, $retained, $subtypeOrder, $roleAccount): array {
        $all = $sumLines($lines, null, $date);
        $sections = ['asset' => [], 'liability' => [], 'equity' => []];
        $totals = ['asset' => 0, 'liability' => 0, 'equity' => 0];
        foreach ($subtypeOrder as $st) {
            foreach ($accounts as $code => $a) {
                if ($a['subtype'] !== $st || ! isset($sections[$a['type']]) || (string) $code === $roleAccount['retained_earnings']) {
                    continue;
                }
                $b = $all[$code] ?? 0;
                if ($b === 0) {
                    continue;
                }
                $shown = $a['type'] === 'asset' ? $b : -$b;
                $sections[$a['type']][$st][] = ['code' => (string) $code, 'name' => $a['name'], 'amount' => $shown];
                $totals[$a['type']] += $shown;
            }
        }
        $re = $retained($lines, $date);
        $totals['equity'] += $re['retained_earnings'] + $re['net_income_this_year'];

        return [
            'assets' => $sections['asset'],
            'liabilities' => $sections['liability'],
            'equity' => $sections['equity'],
            'retained_earnings' => $re['retained_earnings'],
            'net_income_this_year' => $re['net_income_this_year'],
            'total_assets' => $totals['asset'],
            'total_liabilities' => $totals['liability'],
            'total_equity' => $totals['equity'],
            'total_liabilities_and_equity' => $totals['liability'] + $totals['equity'],
        ];
    };

    $incomeStatement = static function (array $lines, string $from, string $to) use ($accounts, $sumLines): array {
        $p = $sumLines($lines, $from, $to);
        $sec = ['income' => [], 'cost_of_sales' => [], 'expense' => [], 'other_income' => [], 'other_expense' => []];
        $tot = array_fill_keys(array_keys($sec), 0);
        foreach ($accounts as $code => $a) {
            if (! isset($sec[$a['subtype']]) || ($p[$code] ?? 0) === 0) {
                continue;
            }
            $shown = $a['type'] === 'income' ? -$p[$code] : $p[$code];
            $sec[$a['subtype']][] = ['code' => (string) $code, 'name' => $a['name'], 'amount' => $shown];
            $tot[$a['subtype']] += $shown;
        }
        $gross = $tot['income'] - $tot['cost_of_sales'];

        return [
            'from' => $from, 'to' => $to,
            'income' => $sec['income'], 'total_income' => $tot['income'],
            'cost_of_sales' => $sec['cost_of_sales'], 'total_cost_of_sales' => $tot['cost_of_sales'],
            'gross_profit' => $gross,
            'expenses' => $sec['expense'], 'total_expenses' => $tot['expense'],
            'other_income' => $sec['other_income'], 'total_other_income' => $tot['other_income'],
            'other_expenses' => $sec['other_expense'], 'total_other_expenses' => $tot['other_expense'],
            'net_income' => $gross - $tot['expense'] + $tot['other_income'] - $tot['other_expense'],
        ];
    };

    $byContact = static function (array $lines, string $date, string $role) use ($roleAccount, $contacts): array {
        $code = $roleAccount[$role];
        $out = [];
        foreach ($lines as $l) {
            if ($l['account'] === $code && $l['date'] <= $date) {
                $out[$l['contact']] = ($out[$l['contact']] ?? 0) + ($role === 'receivables' ? $l['amount'] : -$l['amount']);
            }
        }
        $rows = [];
        foreach ($contacts as $key => $c) {
            if (($out[$key] ?? 0) !== 0) {
                $rows[$c['name']] = $out[$key];
            }
        }

        return ['by_contact' => $rows, 'total' => array_sum($rows)];
    };

    // ---------------------------------------------------------------- reports
    $asOf = $y['report_dates']['as_of'];
    $tbs = $bss = $res = $ar = $ap = [];
    foreach ($asOf as $d) {
        $tbs[$d] = $trialBalance($allLines, $d);
        $bss[$d] = $balanceSheet($allLines, $d);
        $res[$d] = $retained($allLines, $d);
        $ar[$d] = $byContact($allLines, $d, 'receivables');
        $ap[$d] = $byContact($allLines, $d, 'payables');
        $check("trial balance $d: debits equal credits", $tbs[$d]['debit_total'] === $tbs[$d]['credit_total']);
        $check("balance sheet $d: assets equal liabilities plus equity", $bss[$d]['total_assets'] === $bss[$d]['total_liabilities_and_equity']);
        $all = $sumLines($allLines, null, $d);
        $check("receivables by contact $d add up to the account", $ar[$d]['total'] === ($all[$roleAccount['receivables']] ?? 0));
        $check("payables by contact $d add up to the account", $ap[$d]['total'] === -($all[$roleAccount['payables']] ?? 0));
    }
    $iss = [];
    foreach ($y['report_dates']['periods'] as $p) {
        $iss[$p['label']] = $incomeStatement($allLines, $p['from'], $p['to']);
    }

    // The general ledger of every account with a line or a balance in each range.
    $ledgers = [];
    foreach ($y['report_dates']['ledger_ranges'] as $r) {
        $label = $r['from'].' to '.$r['to'];
        foreach ($accounts as $code => $a) {
            $before = 0;
            foreach ($allLines as $l) {
                if ($l['account'] === (string) $code && $l['date'] < $r['from'] && (! $isPl((string) $code) || ! $conv['ledger_income_and_expense_restart_each_fiscal_year'] || $l['date'] >= $fyStart($r['from']))) {
                    $before += $l['amount'];
                }
            }
            $run = $before;
            $rows = [];
            foreach ($allLines as $l) {
                if ($l['account'] !== (string) $code || $l['date'] < $r['from'] || $l['date'] > $r['to']) {
                    continue;
                }
                $run += $l['amount'];
                $e = $entries[$l['entry']];
                $rows[] = ['date' => $l['date'], 'number' => $e['number'], 'memo' => $e['memo'], 'contact' => $l['contact'] === null ? null : $contacts[$l['contact']]['name'], 'debit' => max($l['amount'], 0), 'credit' => max(-$l['amount'], 0), 'balance' => $run];
            }
            if ($rows === [] && $before === 0) {
                continue;
            }
            $ledgers[$label][(string) $code] = ['name' => $a['name'], 'balance_before' => $before, 'lines' => $rows, 'balance_after' => $run];
        }
    }
    // A ledger's closing balance is the trial balance's figure for the account (B5), except retained earnings, which the ledger shows as posted.
    foreach ($ledgers as $label => $ls) {
        $to = substr($label, -10);
        $rb = $reportBalances($allLines, $to);
        $rb[$roleAccount['retained_earnings']] = $sumLines($allLines, null, $to)[$roleAccount['retained_earnings']] ?? 0;
        $ok = true;
        foreach ($rb as $code => $b) {
            $ok = $ok && ($ls[(string) $code]['balance_after'] ?? 0) === $b;
        }
        $check("ledgers $label end at the trial balance's figures", $ok);
    }

    // ---------------------------------------------------------------- invariants
    $grand = 0;
    $debits = $credits = 0;
    foreach ($entries as $e) {
        $s = array_sum(array_column($e['lines'], 'amount'));
        $check('entry '.$e['number'].' sums to zero', $s === 0 && count($e['lines']) >= 2);
        foreach ($e['lines'] as $l) {
            $grand += $l['amount'];
            $l['amount'] > 0 ? $debits += $l['amount'] : $credits -= $l['amount'];
            $check('entry '.$e['number'].' line '.$l['line_no'].' is not zero', $l['amount'] !== 0);
        }
    }
    $check('the whole ledger sums to zero', $grand === 0 && $debits === $credits);

    // Numbers: gapless and unique per sequence, in posting order.
    $numbersOk = true;
    $seen = [];
    foreach ($entries as $e) {
        $seen[$e['sequence']][] = $e['number'];
    }
    foreach ($seen as $seq => $nums) {
        $s = $conv['sequences'][$seq];
        foreach ($nums as $k => $num) {
            $numbersOk = $numbersOk && $num === $s['prefix'].str_pad((string) ($k + 1), $s['padding'], '0', STR_PAD_LEFT);
        }
        $numbersOk = $numbersOk && count(array_unique($nums)) === count($nums);
    }
    $check('entry numbers are gapless and unique in each sequence', $numbersOk);

    // The accounting equation on every day, with retained earnings worked out (B6).
    $equation = [];
    $day = new DateTimeImmutable($y['report_dates']['equation_days']['from']);
    $last = new DateTimeImmutable($y['report_dates']['equation_days']['to']);
    $equationOk = true;
    $cursor = 0;
    $running = [];
    $plBefore = [];
    $count = count($allLines);
    for (; $day <= $last; $day = $day->modify('+1 day')) {
        $d = $day->format('Y-m-d');
        while ($cursor < $count && $allLines[$cursor]['date'] <= $d) {
            $l = $allLines[$cursor++];
            $running[$l['account']] = ($running[$l['account']] ?? 0) + $l['amount'];
        }
        $A = $L = $E = 0;
        $ni = 0;
        foreach ($running as $code => $b) {
            match ($accounts[$code]['type']) {
                'asset' => $A += $b,
                'liability' => $L -= $b,
                'equity' => $E -= $b,
                default => $ni -= $b,
            };
        }
        // Equity as the balance sheet shows it: posted equity, retained earnings worked out, net income this year.
        $re = $retained($allLines, $d);
        $equityShown = $E - $re['posted'] + $re['retained_earnings'] + $re['net_income_this_year'];
        $equationOk = $equationOk && $A === $L + $equityShown && $ni === $re['retained_earnings'] - $re['posted'] + $re['net_income_this_year'];
        $equation[$d] = [$A, $L, $equityShown];
    }
    $check('the accounting equation holds on every day from '.array_key_first($equation).' to '.array_key_last($equation), $equationOk && count($equation) === 396);

    // Each reversal restores every balance: from its date on, the ledger with the pair equals the ledger without it.
    $daily = static function (array $lines, string $from, string $to) use ($sumLines): array {
        $out = [];
        for ($d = new DateTimeImmutable($from); $d <= new DateTimeImmutable($to); $d = $d->modify('+1 day')) {
            $b = array_filter($sumLines($lines, null, $d->format('Y-m-d')), static fn (int $v): bool => $v !== 0);
            ksort($b, SORT_STRING);
            $out[$d->format('Y-m-d')] = $b;
        }

        return $out;
    };
    $end = $y['report_dates']['equation_days']['to'];
    foreach ($entries as $e) {
        if ($e['reversed_by'] === null) {
            continue;
        }
        $rev = $entries[$e['reversed_by']];
        $without = array_values(array_filter($allLines, static fn (array $l): bool => $l['entry'] !== $e['id'] && $l['entry'] !== $rev['id']));
        $check('reversal '.$rev['number'].' of '.$e['number'].' restores every balance on every day from '.$rev['date'], $daily($allLines, $rev['date'], $end) === $daily($without, $rev['date'], $end));
    }
    // And for every entry: reversing it on its own date equals leaving it out, at every report date after.
    $allRestore = true;
    foreach ($entries as $e) {
        $with = $allLines;
        foreach ($e['lines'] as $l) {
            $with[] = ['account' => $l['account'], 'amount' => -$l['amount'], 'date' => $e['date']];
        }
        $without = array_values(array_filter($allLines, static fn (array $l): bool => $l['entry'] !== $e['id']));
        foreach ($asOf as $d) {
            if ($d < $e['date']) {
                continue;
            }
            $a = array_filter($sumLines($with, null, $d), static fn (int $v): bool => $v !== 0);
            $b = array_filter($sumLines($without, null, $d), static fn (int $v): bool => $v !== 0);
            ksort($a, SORT_STRING);
            ksort($b, SORT_STRING);
            $allRestore = $allRestore && $a === $b;
        }
    }
    $check('reversing any entry on its own date leaves every later balance as if it were never posted', $allRestore);

    // ---------------------------------------------------------------- second paths
    // Path B: walk the entries, adding each entry's effect on the five types; compare with path A's statements.
    $typeOfLine = static fn (string $code): string => $accounts[$code]['type'];
    $byType = array_fill_keys(array_keys($types), 0);
    $sortedEntries = $entries;
    usort($sortedEntries, static fn (array $a, array $b): int => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
    $k = 0;
    $byTypeAt = [];
    foreach ($asOf as $d) {
        while ($k < count($sortedEntries) && $sortedEntries[$k]['date'] <= $d) {
            $delta = array_fill_keys(array_keys($types), 0);
            foreach ($sortedEntries[$k]['lines'] as $l) {
                $delta[$typeOfLine($l['account'])] += $l['amount'];
            }
            foreach ($delta as $t => $v) {
                $byType[$t] += $v;
            }
            $k++;
        }
        $byTypeAt[$d] = $byType;
    }
    foreach ($asOf as $d) {
        $bt = $byTypeAt[$d];
        $re = $res[$d];
        $check("$d: entry by entry, the five types add up to zero", array_sum($bt) === 0);
        $check("$d: entry by entry, assets equal the balance sheet's", $bt['asset'] === $bss[$d]['total_assets']);
        $check("$d: entry by entry, liabilities equal the balance sheet's", -$bt['liability'] === $bss[$d]['total_liabilities']);
        $check("$d: entry by entry, all income less all expense since the start equals retained earnings plus net income this year", -($bt['income'] + $bt['expense']) === $re['earlier_years_net_income'] + $re['net_income_this_year']);
    }
    // Net income a second way: the change in net assets, less what the owner put in and took out (posted equity), over each period.
    foreach ($y['report_dates']['periods'] as $p) {
        $dayBefore = (new DateTimeImmutable($p['from']))->modify('-1 day')->format('Y-m-d');
        $netAssets = static function (string $d) use ($allLines, $accounts): int {
            $t = 0;
            foreach ($allLines as $l) {
                if ($l['date'] <= $d && in_array($accounts[$l['account']]['type'], ['asset', 'liability', 'equity'], true)) {
                    $t += $l['amount'];
                }
            }

            return $t;
        };
        $check('income statement '.$p['label'].': net income equals the change in assets less liabilities and posted equity', $iss[$p['label']]['net_income'] === $netAssets($p['to']) - $netAssets($dayBefore));
    }
    // A year's months and quarters add up to the year.
    $sumOf = static fn (array $labels): int => array_sum(array_map(static fn (string $l): int => $iss[$l]['net_income'], $labels));
    $check('the twelve months add up to 2026', $sumOf(array_map(static fn (int $m): string => sprintf('2026-%02d', $m), range(1, 12))) === $iss['2026']['net_income']);
    $check('the four quarters add up to 2026', $sumOf(['2026-Q1', '2026-Q2', '2026-Q3', '2026-Q4']) === $iss['2026']['net_income']);
    $check('retained earnings on January 1, 2027 are 2026\'s net income', $retained($allLines, '2027-01-01')['retained_earnings'] === $iss['2026']['net_income']);

    // ---------------------------------------------------------------- the business's own facts
    $facts = $books['facts'];
    $taxOk = true;
    foreach ($entries as $e) {
        $parts = $tax = 0;
        foreach ($e['lines'] as $l) {
            if ($l['account'] === '4030') {
                $parts -= $l['amount'];
            }
            if ($l['account'] === $roleAccount['sales_tax_payable'] && $e['kind'] === 'journal' && $l['amount'] < 0) {
                $tax -= $l['amount'];
            }
        }
        $taxOk = $taxOk && $parts % 100 === 0 && $tax * 10000 === $parts * $facts['sales_tax_basis_points'];
    }
    $check('every sale\'s sales tax is 8% of its parts, exactly', $taxOk);
    // Each payment of sales tax is the tax collected in the quarter before it (the move-in's balance in January).
    $collected = static function (string $from, string $to) use ($entries, $roleAccount): int {
        $t = 0;
        foreach ($entries as $e) {
            foreach ($e['lines'] as $l) {
                if ($e['kind'] === 'journal' && $l['account'] === $roleAccount['sales_tax_payable'] && $l['amount'] < 0 && $e['date'] >= $from && $e['date'] <= $to) {
                    $t -= $l['amount'];
                }
            }
        }

        return $t;
    };
    $paidTax = [];
    foreach ($entries as $e) {
        foreach ($e['lines'] as $l) {
            if ($l['account'] === $roleAccount['sales_tax_payable'] && $l['amount'] > 0 && $e['kind'] === 'journal') {
                $paidTax[$e['date']] = $l['amount'];
            }
        }
    }
    $check('sales tax paid each quarter is what was collected the quarter before', $paidTax === [
        '2026-01-20' => -($y['entries'][0]['lines'][array_search('2200', array_column($y['entries'][0]['lines'], 'account'), true)]['amount']),
        '2026-04-20' => $collected('2026-01-01', '2026-03-31'),
        '2026-07-20' => $collected('2026-04-01', '2026-06-30'),
        '2026-10-20' => $collected('2026-07-01', '2026-09-30'),
        '2027-01-20' => $collected('2026-10-01', '2026-12-31'),
    ]);
    // The van loan: each payment's interest is the balance times 0.5%, half a cent up; the rest reduces the balance.
    $loanCode = '2700';
    $loanOk = true;
    $loanPayments = 0;
    foreach ($sortedEntries as $e) {
        $interest = $principal = null;
        foreach ($e['lines'] as $l) {
            if ($l['account'] === '8510') {
                $interest = $l['amount'];
            }
            if ($l['account'] === $loanCode && $l['amount'] > 0) {
                $principal = $l['amount'];
            }
        }
        if ($interest === null) {
            continue;
        }
        $owed = -($sumLines($allLines, null, (new DateTimeImmutable($e['date']))->modify('-1 day')->format('Y-m-d'))[$loanCode] ?? 0);
        $loanOk = $loanOk && $interest === intdiv($owed * $facts['van_loan_monthly_rate_per_thousand'] + 500, 1000) && $interest + $principal === $facts['van_loan_payment'];
        $loanPayments++;
    }
    $check('twelve van loan payments, each interest worked from the balance owed', $loanOk && $loanPayments === 12);
    // Insurance: paid once for the year, used up month by month, nothing left at December 31.
    $check('prepaid insurance is used up at $190.00 a month and is zero on December 31, 2026', ($sumLines($allLines, null, '2026-12-31')['1300'] ?? 0) === 0 && ($sumLines($allLines, '2026-01-01', '2026-12-31')['6020'] ?? 0) === 12 * $facts['insurance_monthly']);
    $depOk = true;
    foreach (range(1, 12) as $mm) {
        $label = sprintf('2026-%02d', $mm);
        $want = $facts['depreciation_monthly'][$label] ?? $facts['depreciation_monthly']['from_2026-04'];
        $depOk = $depOk && ($sumLines($allLines, $iss[$label]['from'], $iss[$label]['to'])['6080'] ?? 0) === $want;
    }
    $check('each month\'s depreciation is the business\'s rule', $depOk);
    // Utilities: each month carries its own bill (June's by its accrual, the July reversal and the late bill netting to zero in July).
    $utilOk = true;
    foreach (range(1, 12) as $mm) {
        $label = sprintf('2026-%02d', $mm);
        $utilOk = $utilOk && ($sumLines($allLines, $iss[$label]['from'], $iss[$label]['to'])['6065'] ?? 0) === $facts['utilities_monthly'][$label];
    }
    $check('each month\'s utilities are that month\'s bill', $utilOk);
    // Lines on the receivables and payables accounts name a contact; every contact and account named exists.
    $namesOk = true;
    foreach ($allLines as $l) {
        $namesOk = $namesOk && isset($accounts[$l['account']]) && ($l['contact'] === null || isset($contacts[$l['contact']]));
        foreach ($conv['contact_required_on_role_accounts'] as $role) {
            $namesOk = $namesOk && ($l['account'] !== $roleAccount[$role] || $l['contact'] !== null);
        }
    }
    $check('every line names a known account, and a contact on receivables and payables', $namesOk);

    // ---------------------------------------------------------------- the year closes
    $closes = [];
    foreach ($snapshots as $key => $s) {
        $lines = array_values(array_filter($allLines, static fn (array $l): bool => $l['entry'] <= $s['entries_through']));
        $tb = $trialBalance($lines, $s['closed_through']);
        $openingExists = false;
        foreach ($entries as $e) {
            $openingExists = $openingExists || ($e['kind'] === 'opening' && $e['id'] <= $s['entries_through']);
        }
        $check("year close $key: its checklist is true of the ledger then", $s['checklist']['trial_balance_balances'] === ($tb['debit_total'] === $tb['credit_total']) && $s['checklist']['opening_entry_exists'] === $openingExists);
        $closes[$key] = [
            'closed_through' => $s['closed_through'],
            'entries_posted' => $s['entries_through'],
            'last_number' => $entries[$s['entries_through']]['number'],
            'trial_balance_totals' => [$tb['debit_total'], $tb['credit_total']],
            'net_income_of_the_year' => $netIncome($lines, $fyStart($s['closed_through']), $s['closed_through']),
        ];
    }

    // ---------------------------------------------------------------- what must not post
    $notPosted = [];
    $lockAt = static function (string $afterKey) use ($y): ?string {
        // The lock in force at an attempt. "after" names an entry or a lock change; an attempt
        // after an entry comes before any lock change placed after that same entry.
        $lock = null;
        foreach ($y['entries'] as $e) {
            if ($e['key'] === $afterKey) {
                return $lock;
            }
            foreach ($y['lock_changes'] as $lc) {
                if ($lc['after_entry'] === $e['key']) {
                    $lock = $lc['closed_through'];
                    if ($lc['key'] === $afterKey) {
                        return $lock;
                    }
                }
            }
        }

        throw new RuntimeException('not_posted names an unknown entry or lock change: '.$afterKey);
    };
    foreach ($y['not_posted'] as $np) {
        $lockThen = $lockAt($np['after']);
        $why = [];
        $existing = null;
        if ($np['action'] === 'post') {
            $why = $violations(['kind' => 'journal', 'date' => $np['date'], 'posted_on' => $np['attempted_on'], 'lines' => $np['lines']], $lockThen, $byKey);
        } elseif ($np['action'] === 'reverse') {
            $orig = $entries[$byKey[$np['reverses']]];
            $state = $orig;
            // Whether it was already reversed by then.
            if ($orig['reversed_by'] !== null && $orig['reversed_by'] > $byKey[$np['after']]) {
                $state['reversed_by'] = null;
            }
            $why = $violations(['kind' => 'reversal', 'date' => $np['date']], $lockThen, $byKey, $state);
        } elseif ($np['action'] === 'repost') {
            $src = $entries[$byKey[$np['source_of']]]['source'];
            $existing = $entries[$bySource[$src['type'].'#'.$src['id'].'#'.$src['event']]]['number'];
        } elseif ($np['action'] === 'close') {
            $why = $isMonthEnd($np['closed_through']) ? [] : ['not_a_month_end'];
        } elseif ($np['action'] === 'reopen') {
            $why = trim((string) $np['reason']) === '' ? ['reason_required'] : [];
        }
        sort($why);
        $expected = $np['refused_because'];
        sort($expected);
        $check('not posted: '.$np['key'].' breaks exactly the rules it names', $why === $expected && ($np['outcome'] === 'refused') === ($why !== []));
        $notPosted[] = ['key' => $np['key'], 'action' => $np['action'], 'closed_through_then' => $lockThen, 'outcome' => $np['outcome'], 'refused_because' => $why, 'returns' => $existing];
    }

    // ---------------------------------------------------------------- out
    $money = static fn (array $e): array => [
        'id' => $e['id'],
        'key' => $e['key'],
        'number' => $e['number'],
        'kind' => $e['kind'],
        'date' => $e['date'],
        'posted_on' => $e['posted_on'],
        'source' => $e['source'],
        'memo' => $e['memo'],
        'reverses' => $e['reverses'] === null ? null : $entries[$e['reverses']]['number'],
        'reversed_by' => $e['reversed_by'] === null ? null : $entries[$e['reversed_by']]['number'],
        'debits' => array_sum(array_filter(array_column($e['lines'], 'amount'), static fn (int $a): bool => $a > 0)),
        'lines' => array_map(static fn (array $l): array => ['line_no' => $l['line_no'], 'account' => $l['account'], 'debit' => max($l['amount'], 0), 'credit' => max(-$l['amount'], 0), 'contact' => $l['contact'] === null ? null : $contacts[$l['contact']]['name']], $e['lines']),
    ];

    return [
        'about' => 'SYNTHETIC. What expectations.php works out from year.json: Larkspur Piano Service\'s ledger, 2026 and January 2027. Amounts in cents. Statements show an amount on its account\'s normal side; a negative amount is shown in brackets. Not edited by hand.',
        'counts' => [
            'accounts' => count($accounts),
            'contacts' => count($contacts),
            'entries' => count($entries),
            'lines' => count($allLines),
            'by_kind' => array_count_values(array_column($entries, 'kind')),
            'lock_changes' => count($lockLog),
            'not_posted' => count($notPosted),
            'ledger_debits' => $debits,
        ],
        'entries' => array_values(array_map($money, $entries)),
        'numbering' => array_map(static fn (array $n): array => ['count' => count($n), 'first' => $n[0], 'last' => $n[count($n) - 1]], $seen),
        'lock_changes' => $lockLog,
        'year_closes' => $closes,
        'not_posted' => $notPosted,
        'trial_balances' => $tbs,
        'balance_sheets' => $bss,
        'retained_earnings' => $res,
        'income_statements' => $iss,
        'receivables' => $ar,
        'payables' => $ap,
        'ledgers' => $ledgers,
        'equation_by_day' => ['columns' => ['assets', 'liabilities', 'equity'], 'days' => $equation],
        'checks' => ['total' => count($checks), 'failed' => array_values(array_filter($checks, static fn (array $c): bool => ! $c['ok']))],
    ];
})();

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $json = json_encode($larkspur, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    $target = __DIR__.'/expected.json';
    if (in_array('--check', $argv, true)) {
        if (! is_file($target) || file_get_contents($target) !== $json) {
            fwrite(STDERR, "FAIL: expected.json is not what expectations.php works out. Run it without --check.\n");
            exit(1);
        }
        if ($larkspur['checks']['failed'] !== []) {
            fwrite(STDERR, 'FAIL: '.count($larkspur['checks']['failed'])." checks failed (see expected.json, checks).\n");
            exit(1);
        }
        echo 'PASS: expected.json is current; '.$larkspur['checks']['total']." checks pass.\n";
        exit(0);
    }
    file_put_contents($target, $json);
    echo 'Wrote '.$target.'; '.$larkspur['checks']['total'].' checks, '.count($larkspur['checks']['failed'])." failed.\n";
}

return $larkspur;
